<?php

namespace App\Platform\Funnel;

use App\Models\Conversation;
use App\Models\ConversationFunnelState;
use App\Models\Product;
use App\Models\SalesFunnel;
use App\Platform\Commerce\AccessDecision;
use App\Platform\Commerce\CommerceResponder;
use App\Platform\Commerce\OpeningMessage;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Interprets a published funnel: reads where the conversation is, evaluates
 * the configured rules and decides what comes next. It knows no product: all
 * it reads is the definition. It never sends a message, charges or grants
 * access: the pipeline executes its decisions with the Core's services, and
 * the state only moves once the customer got the reply.
 *
 * Rules that need no model (phrases, a plan named, limits) are evaluated
 * first, so they cost no call; intents come in the same call as the reply. An
 * uncertain intent moves nothing: the conversation stays in its stage.
 */
class SalesFunnelRunner
{
    public function __construct(
        private readonly FunnelStates $states,
        private readonly OpeningMessage $openings,
        private readonly CommerceResponder $commerce,
    ) {}

    /** A funnel applies to a customer without access; the rest is the Core's. */
    public function appliesTo(Product $product, AccessDecision $access): bool
    {
        return $product->requiresSubscription() && ! $access->allowed && $product->activeFunnel() !== null;
    }

    /**
     * A funnel is for who never had the product. An expired or revoked
     * subscription is not a prospect: that customer gets the Core's own answer
     * about their state and how to renew, and no opening nor free replies.
     */
    public function isProspect(AccessDecision $access): bool
    {
        return $access->reason === AccessDecision::NO_SUBSCRIPTION;
    }

    public function begin(Conversation $conversation, Product $product, SalesFunnel $funnel, AccessDecision $access, string $message): FunnelStep
    {
        $definition = $funnel->funnelDefinition();
        $state = $this->states->find($conversation, $product);

        // Only a funnel not started yet opens: a later message, or another ad, never starts it again; nor
        // does a customer who already chose a plan, whose payment is open, get the product presented.
        // It goes out in place of the first step, unless the message itself asks to buy or for the plans.
        $opening = $state === null && $access->openPayment === null ? $this->openings->for($product) : null;
        $presented = fn () => FunnelStep::literal($definition, $opening, $definition->startStage, $definition->openingConsumesFreeReply && $definition->freeRepliesLimit > 0, isOpening: true);

        [$current, $interactions] = $this->position($definition, $state);
        $exhausted = $definition->freeRepliesLimit > 0 && ! $access->sampleAvailable;
        $visited = [];

        while (true) {
            if (isset($visited[$current->key])) {
                // A configuration going in circles never loops: it stops where it is.
                return $current->isMessage() ? FunnelStep::blocked($definition) : FunnelStep::converse($definition, $current, $interactions, false);
            }

            $visited[$current->key] = true;

            if ($current->isMessage()) {
                return $opening !== null ? $presented() : FunnelStep::literal($definition, $current->text, (string) $current->next, $current->usesFreeReplies);
            }

            $rule = $this->deterministicRule($current, $product, $message, $interactions, $exhausted);

            if ($rule !== null && $rule['action'] !== FunnelDefinition::ACTION_STAY) {
                // A purchase or the plans the message asks for go first; anything else waits for the presentation.
                if ($opening !== null && ! ($this->askedInMessage($rule) && $rule['action'] !== FunnelDefinition::ACTION_GO_TO)) {
                    return $presented();
                }

                if ($rule['action'] !== FunnelDefinition::ACTION_GO_TO) {
                    $next = $rule['stage'] ?? $current->key;

                    return FunnelStep::action($definition, $rule['action'], $next, $next === $current->key ? $interactions : 0);
                }

                $current = $definition->stage($rule['stage']);
                $interactions = 0;

                continue;
            }

            // In a guided funnel every message is first a commercial turn, with
            // or without free replies left: the Core gives a free reply only
            // to a request for content (ConversationPipeline::commercialTurn()).
            if ($current->usesFreeReplies && $definition->guided) {
                $action = GuidedFunnel::commercialAction($message);

                return match (true) {
                    $action !== null => FunnelStep::action($definition, $action, $current->key, $interactions),
                    $opening !== null => $presented(),
                    default => FunnelStep::read($definition, $current, $interactions),
                };
            }

            if ($opening !== null) {
                return $presented();
            }

            if ($current->usesFreeReplies && $exhausted) {
                $target = $definition->onFreeRepliesExhausted !== null ? $definition->stage($definition->onFreeRepliesExhausted) : null;

                if ($target === null || isset($visited[$target->key])) {
                    return FunnelStep::blocked($definition);
                }

                $current = $target;
                $interactions = 0;

                continue;
            }

            return FunnelStep::converse($definition, $current, $interactions, $current->usesFreeReplies);
        }
    }

    /**
     * What follows the model's reply. Rules go in their configured order; an
     * intent counts only if the model is sure enough.
     */
    public function afterReply(FunnelStep $step, StageReply $reply): FunnelOutcome
    {
        $definition = $step->definition;
        $stage = $step->stage;
        $interactions = $step->interactions + 1;

        foreach ($stage->rules as $rule) {
            $matches = match ($rule['condition']) {
                FunnelDefinition::WHEN_INTENT => $reply->intent === $rule['value'] && $reply->confidence >= $rule['min_confidence'],
                FunnelDefinition::WHEN_ANY_REPLY => true,
                default => false,
            };

            if (! $matches || $rule['action'] === FunnelDefinition::ACTION_STAY) {
                if ($matches) {
                    break;
                }

                continue;
            }

            if ($rule['action'] === FunnelDefinition::ACTION_GO_TO) {
                return $this->moveTo($definition, $rule['stage']);
            }

            $next = $rule['stage'] ?? $stage->key;

            return new FunnelOutcome($next, $next === $stage->key ? $interactions : 0, $rule['action']);
        }

        if ($stage->maxInteractions !== null && $interactions >= $stage->maxInteractions) {
            return $this->moveTo($definition, (string) $stage->onLimit);
        }

        return new FunnelOutcome($stage->key, $interactions);
    }

    /**
     * Which read a guided funnel's commercial turn may take for this message
     * (FunnelStates::takeRead()), or null: the after_limit_reads, then a grace
     * read per free reply left ($freeLeft), then one per reactivation sent.
     * Without certainty there is none: the customer gets the Core's reply
     * instead, and no call goes unaccounted.
     */
    public function takeLimitRead(Conversation $conversation, Product $product, SalesFunnel $funnel, string $stage, ?string $wamid, int $freeLeft = 0, ?string $reactivationEpisode = null): ?string
    {
        try {
            return $this->states->takeRead($conversation, $product, $funnel, $stage, $wamid, max(0, (int) config('botinker.sales_funnels.guided.after_limit_reads', 5)), max(0, $freeLeft), $reactivationEpisode);
        } catch (Throwable $e) {
            Log::error('FUNNEL_LIMIT_READ_NOT_TAKEN', ['conversation_id' => $conversation->id, 'product_id' => $product->id, 'error' => $e::class]);

            return null;
        }
    }

    /**
     * A commercial turn that became a free reply gives its read back: the
     * free replies are bounded by their own limit. A failure only leaves the
     * read spent, which is the safe side.
     */
    public function releaseLimitRead(Conversation $conversation, Product $product, ?string $wamid, string $kind = FunnelStates::READ): void
    {
        try {
            $this->states->releaseLimitRead($conversation, $product, $wamid, $kind);
        } catch (Throwable $e) {
            Log::error('FUNNEL_LIMIT_READ_NOT_RELEASED', ['conversation_id' => $conversation->id, 'product_id' => $product->id, 'error' => $e::class]);
        }
    }

    /**
     * Whether this message may carry the conversation's contextual close
     * (FunnelStates::claimClosing()), once every closing_reply.interval_hours.
     * Without certainty it may not: the safer replies go instead.
     */
    public function claimClosing(Conversation $conversation, Product $product, SalesFunnel $funnel, string $stage, ?string $wamid): ?string
    {
        try {
            return $this->states->claimClosing($conversation, $product, $funnel, $stage, $wamid, self::closingIntervalHours());
        } catch (Throwable $e) {
            Log::error('FUNNEL_CLOSING_NOT_CLAIMED', ['conversation_id' => $conversation->id, 'product_id' => $product->id, 'error' => $e::class]);

            return null;
        }
    }

    /** Whether this message's close already went out: a later delivery of it sends nothing again. */
    public function closingSent(Conversation $conversation, Product $product, ?string $wamid): bool
    {
        try {
            return $this->states->closingSent($conversation, $product, $wamid);
        } catch (Throwable $e) {
            Log::error('FUNNEL_CLOSING_NOT_READ', ['conversation_id' => $conversation->id, 'product_id' => $product->id, 'error' => $e::class]);

            return false;
        }
    }

    /**
     * The close went out. A failure only leaves it pending, which holds the
     * interval as well: the safe side, and the job must not fail after a send.
     */
    public function confirmClosing(Conversation $conversation, Product $product, ?string $wamid): void
    {
        try {
            $this->states->confirmClosing($conversation, $product, $wamid, self::closingIntervalHours());
        } catch (Throwable $e) {
            Log::error('FUNNEL_CLOSING_NOT_CONFIRMED', ['conversation_id' => $conversation->id, 'product_id' => $product->id, 'error' => $e::class]);
        }
    }

    /**
     * The close was not sent: given back, held for this message's retry for
     * $holdMinutes. A failure only leaves it pending: no other close this interval.
     */
    public function releaseClosing(Conversation $conversation, Product $product, ?string $wamid, int $holdMinutes): void
    {
        try {
            $this->states->releaseClosing($conversation, $product, $wamid, $holdMinutes);
        } catch (Throwable $e) {
            Log::error('FUNNEL_CLOSING_NOT_RELEASED', ['conversation_id' => $conversation->id, 'product_id' => $product->id, 'error' => $e::class]);
        }
    }

    /** A refusal keeps the contextual close away for an interval; a failure never fails the turn. */
    public function markDeclined(Conversation $conversation, Product $product, SalesFunnel $funnel, string $stage): void
    {
        try {
            $this->states->markDeclined($conversation, $product, $funnel, $stage, self::closingIntervalHours());
        } catch (Throwable $e) {
            Log::error('FUNNEL_DECLINE_NOT_MARKED', ['conversation_id' => $conversation->id, 'product_id' => $product->id, 'error' => $e::class]);
        }
    }

    private static function closingIntervalHours(): int
    {
        return max(1, (int) config('botinker.sales_funnels.guided.closing_reply.interval_hours', 24));
    }

    /**
     * Only after the customer got the reply, and outside any transaction (see
     * FunnelStates). The message already went out: a failure here must not
     * fail the job, or a retry would send it again.
     */
    public function advance(Conversation $conversation, Product $product, SalesFunnel $funnel, string $stage, int $interactions): void
    {
        try {
            $this->states->save($conversation, $product, $funnel, $stage, $interactions);
        } catch (Throwable $e) {
            Log::error('FUNNEL_STATE_NOT_SAVED', ['conversation_id' => $conversation->id, 'product_id' => $product->id, 'stage' => $stage, 'error' => $e::class]);
        }
    }

    /** The turn of this inbound message starts: a state it creates is its entry (FunnelStates::forTurn()). */
    public function forTurn(?string $wamid): void
    {
        $this->states->forTurn($wamid);
    }

    /**
     * Stamps the entry on the state this turn created (FunnelStates::stampEntry()).
     * After the reply went out: a failure is logged, never fails the job.
     */
    public function stampEntry(Conversation $conversation, Product $product, SalesFunnel $funnel, FunnelEntry $entry): void
    {
        try {
            $this->states->stampEntry($conversation, $product, $funnel, $entry);
        } catch (Throwable $e) {
            Log::error('FUNNEL_ENTRY_NOT_STAMPED', ['conversation_id' => $conversation->id, 'product_id' => $product->id, 'error' => $e::class]);
        }
    }

    /**
     * The presentation went out (FunnelStates::markOpeningSent()): for the
     * conversion dashboard only. A failure is logged, never fails the job.
     */
    public function markOpeningSent(Conversation $conversation, Product $product): void
    {
        try {
            $this->states->markOpeningSent($conversation, $product);
        } catch (Throwable $e) {
            Log::error('FUNNEL_OPENING_NOT_MARKED', ['conversation_id' => $conversation->id, 'product_id' => $product->id, 'error' => $e::class]);
        }
    }

    /**
     * A stage reached after a reply: a message stage goes out in that same
     * reply, so the customer never gets two messages in a row.
     */
    private function moveTo(FunnelDefinition $definition, string $key): FunnelOutcome
    {
        $target = $definition->stage($key);

        return $target->isMessage()
            ? new FunnelOutcome((string) $target->next, 0, null, $target->text)
            : new FunnelOutcome($target->key, 0);
    }

    /**
     * The conversation's stage in this version. A stage a newer version no
     * longer has goes to the start, without repeating the opening.
     *
     * @return array{0: FunnelStage, 1: int}
     */
    private function position(FunnelDefinition $definition, ?ConversationFunnelState $state): array
    {
        $current = $state !== null ? $definition->stage($state->stage) : null;

        return $current !== null ? [$current, $state->stage_interactions] : [$definition->start(), 0];
    }

    /**
     * The rule fired on what the message says (a phrase, a plan named), not
     * on the conversation's position or counters.
     *
     * @param  array<string, mixed>  $rule
     */
    private function askedInMessage(array $rule): bool
    {
        return in_array($rule['condition'], [FunnelDefinition::WHEN_PHRASE, FunnelDefinition::WHEN_PLAN_NAMED], true);
    }

    /**
     * @return array{condition: string, value: mixed, min_confidence: float, action: string, stage: ?string}|null
     */
    private function deterministicRule(FunnelStage $stage, Product $product, string $message, int $interactions, bool $exhausted): ?array
    {
        $normalized = OpeningMessage::normalize($message);

        foreach ($stage->rules as $rule) {
            $matches = match ($rule['condition']) {
                FunnelDefinition::WHEN_PHRASE => in_array($normalized, array_map(OpeningMessage::normalize(...), $rule['value']), true),
                FunnelDefinition::WHEN_PLAN_NAMED => $this->commerce->choosesPlan($message, $product),
                FunnelDefinition::WHEN_INTERACTIONS => $interactions >= $rule['value'],
                FunnelDefinition::WHEN_FREE_EXHAUSTED => $exhausted,
                default => false,
            };

            if ($matches) {
                return $rule;
            }
        }

        return null;
    }
}
