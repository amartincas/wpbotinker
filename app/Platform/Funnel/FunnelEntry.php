<?php

namespace App\Platform\Funnel;

use Carbon\CarbonInterface;

/**
 * What is known of an inbound message before its turn records anything:
 * its WhatsApp id, the customer's own earlier messages to the store and the
 * Click-to-WhatsApp referral Meta sent with it, if any. A funnel state this
 * turn created is stamped with it once (FunnelStates::stampEntry()).
 */
final class FunnelEntry
{
    public function __construct(
        public readonly ?string $wamid,
        public readonly int $priorUserMessages,
        /** The message's arrival (conversations.last_session_at): without a WhatsApp id, only a state created since then is this entry's. */
        public readonly ?CarbonInterface $arrivedAt,
        /** referral.source_id: the Facebook id of the ad or of the post, as source_type says. */
        public readonly ?string $referralSourceId = null,
        /** referral.source_type: "ad" or "post". */
        public readonly ?string $referralSourceType = null,
        /** referral.ctwa_clid: the click id, not an ad id; absent for WhatsApp Status ads. */
        public readonly ?string $ctwaClid = null,
    ) {}

    /**
     * The referral as the webhook gives it, only its short text fields.
     *
     * @param  array<string, mixed>|null  $referral
     */
    public static function referralField(?array $referral, string $key, int $max = 255): ?string
    {
        $value = $referral[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, $max) : null;
    }
}
