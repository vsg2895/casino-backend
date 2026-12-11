<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Mail\Contracts\SenderOverridable;
use App\Mail\WarmupCustomMessage;
use App\Models\Site;
use App\Models\VerificationPromotionEmail;
use App\Services\PostVerificationPromotionEmailService;
use App\Services\PromotionEmailService;
use App\Services\SubscriptionEmailService;
use App\Services\VerifyEmailService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Mail\Mailable;
use InvalidArgumentException;

/**
 * Renders a site email template for a WARMUP address.
 *
 * Why this exists instead of {@see EmailTemplateCatalog::build()}: that method
 * needs a {@see \App\Models\Newsletter} model, and the only way to get one for an
 * arbitrary address is `Newsletter::firstOrCreate()` — which is what the
 * SendGrid/Mailgun test buttons do. Reusing it here would insert EVERY warmup
 * address into the subscriber list of the chosen site, corrupting the audience of
 * every future campaign. Warmup must never write to `newsletters`.
 *
 * Each mail service already exposes a builder that needs only a Site, its stored
 * template and an address, minting its own well-formed sample unsubscribe token.
 * That is the seam used here — no subscriber row, no query, no side effects.
 *
 * Nothing in the promotion send path is touched: this class only READS the same
 * per-site template services the scheduled campaign reads.
 */
final class WarmupMailResolver
{
    /**
     * The operator's own subject + HTML, typed in the send dialog. Not a catalog
     * type: it has no per-site stored row, so it lives here, beside the policy
     * list it belongs to. The content travels as {@see WarmupCustomContent}.
     */
    public const string TYPE_CUSTOM = 'custom';

    public const string CUSTOM_LABEL = 'Custom HTML';

    public const string CUSTOM_DESCRIPTION = 'Your own subject and HTML, sent as typed with a generated plain-text part. '
        .'Preview it before sending.';

    /**
     * Templates a warmup send may use.
     *
     * A POLICY list, deliberately narrower than what {@see build()} can render.
     * Widening or narrowing warmup is therefore a one-line change here, with no
     * risk of leaving a branch that renders something the send would reject.
     *
     * Excluded on purpose:
     *  - SUBSCRIBE — a welcome message to an address that never subscribed.
     *  - PROMOTION_AFTER_VERIFICATION — its whole premise is a subscriber who just
     *    confirmed their email, which a seed address never did.
     *  - VERIFY — offered until 2026-11-05 and replaced by CUSTOM at the operator's
     *    request: its confirmation link resolves to nothing for a seed address.
     *    History rows written with it keep their label.
     *
     * @return list<string>
     */
    public const array ALLOWED_TEMPLATES = [
        EmailTemplateCatalog::TYPE_PROMOTION,
        self::TYPE_CUSTOM,
    ];

    public function __construct(
        private readonly SubscriptionEmailService $subscription,
        private readonly PromotionEmailService $promotion,
        private readonly VerifyEmailService $verify,
        private readonly PostVerificationPromotionEmailService $postVerification,
    ) {}

    public static function supports(string $type): bool
    {
        return in_array($type, self::ALLOWED_TEMPLATES, true);
    }

    /** Human-readable name of any warmup template key, custom included. */
    public static function label(string $type, EmailTemplateCatalog $catalog): string
    {
        return $type === self::TYPE_CUSTOM ? self::CUSTOM_LABEL : $catalog->label($type);
    }

    /**
     * Site templates already resolved during this batch, keyed "{siteId}:{type}".
     *
     * Without it, `…OrDefault()` ran once PER RECIPIENT: a `firstOrCreate` query
     * and a freshly hydrated model for every address, so a 100-address batch paid
     * 100 redundant SELECTs and left 100 model graphs for the collector. The
     * template cannot change mid-batch anyway — a run should render one consistent
     * version of it — so resolving once is both cheaper and more correct.
     *
     * Scoped to the resolver instance, which the container builds per job, so the
     * cache dies with the batch and never leaks across runs.
     *
     * @var array<string, Model>
     */
    private array $templates = [];

    /**
     * The fully rendered mailable for one warmup address.
     *
     * Uses each site's STORED template (`…OrDefault()`), so what a warmup send
     * puts on the wire is byte-for-byte what a real send of that template would
     * produce — which is the point: warming a mailbox with mail that looks
     * nothing like your real traffic teaches the receiving side nothing useful.
     *
     * ── $unsubscribeUrl — the address's OWN opt-out link ────────────────────
     *
     * Passed by {@see \App\Jobs\SendWarmupBatchJob} from the warmup row's
     * token. Without it the promotion branch falls back to `previewMail()`,
     * whose token is a fresh random string belonging to nobody — fine for the
     * admin preview it was written for, and wrong on the wire: the footer link
     * and the `List-Unsubscribe` header both resolved to nothing, so a seed
     * mailbox that clicked "unsubscribe" stayed on the list and kept receiving
     * warmup mail. An address that cannot opt out reports spam instead, which
     * damages the very reputation a warmup run exists to build.
     *
     * The same URL serves both the visible link and the one-click POST target:
     * the warmup opt-out route answers GET with a confirm page and POST by
     * acting — see {@see \App\Models\Contracts\TokenAddressable::oneClickUrl()}.
     *
     * The branches other than promotion and custom keep `previewMail()`: they
     * are not in {@see ALLOWED_TEMPLATES}, so no send can reach them, and
     * minting a well-formed sample token is the right behaviour for the
     * preview callers that can.
     */
    public function build(
        string $type,
        Site $site,
        string $email,
        ?WarmupCustomContent $custom = null,
        ?string $unsubscribeUrl = null,
    ): Mailable&SenderOverridable {
        return match ($type) {
            // The run's own content, read once per batch by the caller. Without it
            // there is nothing to send, which is a broken run rather than a reason
            // to fall back to some other template.
            self::TYPE_CUSTOM => $custom !== null
                ? new WarmupCustomMessage($custom, $site->name, $unsubscribeUrl)
                : throw new InvalidArgumentException('A custom warmup send needs its subject and HTML.'),
            EmailTemplateCatalog::TYPE_SUBSCRIBE => $this->subscription->previewMail(
                $site,
                $this->template($site, $type, static fn (Site $s): Model => $s->emailTemplateOrDefault()),
                $email,
            ),
            EmailTemplateCatalog::TYPE_PROMOTION => $unsubscribeUrl === null
                ? $this->promotion->previewMail(
                    $site,
                    $this->template($site, $type, static fn (Site $s): Model => $s->promotionEmailOrDefault()),
                    $email,
                )
                : $this->promotion->mailWithLinks(
                    $site,
                    $this->template($site, $type, static fn (Site $s): Model => $s->promotionEmailOrDefault()),
                    $email,
                    $unsubscribeUrl,
                    $unsubscribeUrl,
                ),
            EmailTemplateCatalog::TYPE_VERIFY => $this->verify->previewMail(
                $site,
                $this->template($site, $type, static fn (Site $s): Model => $s->verifyEmailOrDefault()),
                $email,
            ),
            // The one GLOBAL template here: not per-site, so the cache key is the
            // type alone and the Site only resolves placeholders.
            EmailTemplateCatalog::TYPE_PROMOTION_AFTER_VERIFICATION => $this->postVerification->previewMail(
                $site,
                $this->template($site, $type, static fn (Site $s): Model => VerificationPromotionEmail::current()),
                $email,
            ),
            default => throw new InvalidArgumentException(
                "Template [{$type}] cannot be used for a warmup send.",
            ),
        };
    }

    /**
     * Release the cached templates.
     *
     * Called by the batch job once its recipients are done. The resolver itself is
     * short-lived, but a template row carries the full rendered copy of an email,
     * and holding it until the container drops the instance keeps that alive for
     * the rest of the job's teardown for no reason.
     */
    public function flushTemplates(): void
    {
        $this->templates = [];
    }

    /** @param callable(Site): Model $resolve */
    private function template(Site $site, string $type, callable $resolve): Model
    {
        return $this->templates[$site->id . ':' . $type] ??= $resolve($site);
    }
}
