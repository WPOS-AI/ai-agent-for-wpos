<?php

declare(strict_types=1);

namespace WposSeo\Bootstrap;

defined('ABSPATH') || exit;

use WposSeo\Contracts\ChangeSet;
use WposSeo\Contracts\ChangeSetItem;
use WposSeo\Contracts\ActorContext;
use WposSeo\Contracts\FieldId;
use WposSeo\Contracts\FieldIntent;
use WposSeo\Contracts\PlanOpts;
use WposSeo\Contracts\ProviderInfo;
use WposSeo\Contracts\ResultEnvelope;
use WposSeo\Contracts\Schema;
use WposSeo\Contracts\Selector;
use WposSeo\Contracts\SeoProviderAdapter;
use WposSeo\Contracts\StateProjectorInterface;
use WposSeo\Contracts\SubjectUrn;
use WposSeo\Contracts\TransactionEngineInterface;
use WposSeo\Tools\Control\Service\AdapterMigrationServiceInterface;

/**
 * Integration binding for the M4 {@see AdapterMigrationServiceInterface}
 * (adapter.import / adapter.handoff) wired to the active {@see SeoProviderAdapter}
 * and the M2 {@see TransactionEngineInterface} (CONTRACT §7 migration ladder:
 * SHADOW → TAKEOVER → DECOMMISSION).
 *
 *  - import() (direction=pull, the default) reads one subject's incumbent SEO
 *    via the adapter and writes it as WPOS SEO facts (provenance source = the
 *    incumbent id) through a plan/apply. Bulk (whole-site) import needs a
 *    subject-enumeration backend not frozen in the kernel; this baseline
 *    imports a single `subject_urn` per call and the tool/caller iterates.
 *  - sync()/previewSync() (direction=push) mirror journaled WPOS SEO state
 *    INTO the active incumbent's storage — the REPAIR path for adapter drift
 *    (USABILITY-FINDINGS #13: facts written standalone never reach an
 *    incumbent activated later, so the live site silently regresses).
 *    Subjects are enumerated from wp_wpos_seo_state (or scoped by `subject_urn`);
 *    per subject the projected state's present SEO fields are written through
 *    adapter->write()/invalidate(). FieldId::Content and lossy-declared
 *    fields are skipped honestly (adapters map SEO meta only). NO facts are
 *    appended — the journal already holds the truth. A successful whole-site
 *    push clears the wpos_seo_adapter_drift tripwire.
 *  - handoff() advances the persisted migration mode. TAKEOVER makes WPOS SEO
 *    render the head (the renderer hook + adapter->takeoverRender()).
 *    DECOMMISSION is destructive and gated upstream by wpos_seo_render_authority.
 */
final class AdapterMigrationService implements AdapterMigrationServiceInterface
{
    public const MODE_OPTION = 'wpos_seo_migration_mode';

    /**
     * $projector/$wpdb/$drift back the push direction (projection reads,
     * wp_wpos_seo_state subject enumeration, drift-flag clearing); they are
     * optional so existing pull-only constructions keep working.
     */
    public function __construct(
        private readonly SeoProviderAdapter $adapter,
        private readonly TransactionEngineInterface $engine,
        private readonly ?StateProjectorInterface $projector = null,
        private readonly ?object $wpdb = null,
        private readonly ?AdapterDriftMonitor $drift = null,
    ) {
    }

    public function previewImport(array $options, ActorContext $ctx): array
    {
        $subject = $this->subject($options);
        if ($subject === null) {
            return $this->needsSubject();
        }

        $changeSet = $this->readIncumbent($subject);
        $plan = $this->engine->plan(
            Selector::urnList([$subject]),
            $changeSet,
            $this->opts($ctx, ResultEnvelope::MODE_PLAN, null),
        );

        return ['mode' => 'plan', 'subject_urn' => $subject->toString(), 'plan' => $plan->toArray()];
    }

    public function import(array $options, ActorContext $ctx, ?string $eventUlid): array
    {
        $subject = $this->subject($options);
        if ($subject === null) {
            return $this->needsSubject();
        }

        $changeSet = $this->readIncumbent($subject);
        $plan = $this->engine->plan(
            Selector::urnList([$subject]),
            $changeSet,
            $this->opts($ctx, ResultEnvelope::MODE_APPLY, $eventUlid),
        );
        $envelope = $this->engine->apply($plan->planId, $eventUlid);

        return [
            'subject_urn' => $subject->toString(),
            'imported_from' => $this->adapter->id(),
            'ok' => $envelope->ok,
            'run_id' => $envelope->runId?->toString(),
            'data' => $envelope->data,
            'warnings' => $envelope->warnings,
        ];
    }

    public function previewSync(array $options, ActorContext $ctx): array
    {
        return $this->pushSync($options, dryRun: true);
    }

    public function sync(array $options, ActorContext $ctx, ?string $eventUlid): array
    {
        // NOTE: no facts are written in the push direction, so there is no
        // journal-level idempotency key to honor; adapter writes themselves
        // are idempotent per (subject, value). $eventUlid is accepted for
        // interface symmetry with import().
        return $this->pushSync($options, dryRun: false);
    }

    /**
     * The journal→incumbent push (adapter.import direction=push). Preview mode
     * computes counts + per-subject field lists with NO writes.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function pushSync(array $options, bool $dryRun): array
    {
        $base = [
            'direction' => 'push',
            'mode' => $dryRun ? 'plan' : 'apply',
            'adapter' => $this->adapter->id(),
        ];

        if ($this->projector === null) {
            return $base + [
                'synced' => 0,
                'error' => 'Push-sync requires the state projector; construct AdapterMigrationService with one.',
            ];
        }

        $caps = $this->adapter->capabilities();
        if (!$caps->canWrite) {
            return $base + [
                'synced' => 0,
                'error' => 'Active adapter "' . $this->adapter->id() . '" cannot write; push-sync is impossible.',
            ];
        }

        $single = $this->subject($options);
        $subjects = $single !== null ? [$single] : $this->journaledSubjects();

        $results = [];
        $warnings = [];
        $fieldsTotal = 0;
        $written = 0;
        $errors = 0;

        foreach ($subjects as $urn) {
            $state = $this->projector->project($urn);

            $items = [];
            $fields = [];
            $skipped = [];
            foreach (FieldId::seoFields() as $field) {
                if (!$state->has($field)) {
                    continue;
                }
                if ($caps->isLossy($field)) {
                    $skipped[] = $field->value;
                    $warnings[] = 'Field "' . $field->value . '" is declared lossy/unsupported on "'
                        . $this->adapter->id() . '"; skipped for ' . $urn->toString() . '.';
                    continue;
                }
                $items[] = new ChangeSetItem($field, FieldIntent::set($state->get($field)), 'Push-sync from WPOS SEO journal');
                $fields[] = $field->value;
            }
            if ($state->has(FieldId::Content)) {
                // Body edits never mirror to SEO-meta adapters (kernel rule);
                // wp_posts is kept in sync by the content sink at write/rollback time.
                $skipped[] = FieldId::Content->value;
            }

            $entry = [
                'subject_urn' => $urn->toString(),
                'fields' => $fields,
                'skipped_fields' => $skipped,
                'errors' => [],
            ];
            $fieldsTotal += count($fields);

            if (!$dryRun && $items !== []) {
                $result = $this->adapter->write($urn, new ChangeSet($items));
                $this->adapter->invalidate($urn);

                $entry['written'] = array_map(static fn (FieldId $f): string => $f->value, $result->writtenFields);
                foreach ($result->lossy as $lossyField) {
                    $warnings[] = 'Field "' . $lossyField->value . '" was down-encoded with loss on "'
                        . $this->adapter->id() . '" for ' . $urn->toString() . '.';
                }
                if (!$result->ok) {
                    $entry['errors'][] = 'Adapter write failed for ' . $urn->toString() . '.';
                    $errors++;
                } else {
                    $written += count($result->writtenFields);
                }
            } elseif (!$dryRun) {
                $entry['written'] = [];
            }

            $results[] = $entry;
        }

        // A clean WHOLE-SITE push means the incumbent now mirrors every
        // journaled subject — the drift tripwire can stand down. A scoped
        // (single-subject) push leaves it set: other subjects may still lag.
        $driftCleared = false;
        if (!$dryRun && $single === null && $errors === 0) {
            $this->drift?->clear();
            $driftCleared = $this->drift !== null;
        }

        return $base + [
            'subjects' => count($subjects),
            'fields_total' => $fieldsTotal,
            'written' => $dryRun ? 0 : $written,
            'results' => $results,
            'warnings' => $warnings,
            'drift_cleared' => $driftCleared,
        ];
    }

    /**
     * Every distinct subject present in the wp_wpos_seo_state projection.
     *
     * @return list<SubjectUrn>
     */
    private function journaledSubjects(): array
    {
        if ($this->wpdb === null || !isset($this->wpdb->prefix) || !method_exists($this->wpdb, 'get_col')) {
            return []; // no journal access wired (unit runtime).
        }

        $table = $this->wpdb->prefix . Schema::TABLE_STATE;
        $rows = $this->wpdb->get_col("SELECT DISTINCT subject_urn FROM {$table} ORDER BY subject_urn");

        $urns = [];
        foreach (is_array($rows) ? $rows : [] as $raw) {
            try {
                $urns[] = SubjectUrn::parse((string) $raw);
            } catch (\InvalidArgumentException) {
                // Unparseable row: skip rather than abort the whole sync.
            }
        }

        return $urns;
    }

    public function handoff(string $targetMode, ActorContext $ctx, ?string $reason): array
    {
        $targetMode = match ($targetMode) {
            ProviderInfo::MIGRATION_SHADOW,
            ProviderInfo::MIGRATION_TAKEOVER,
            ProviderInfo::MIGRATION_DECOMMISSION => $targetMode,
            default => ProviderInfo::MIGRATION_SHADOW,
        };

        if ($targetMode !== ProviderInfo::MIGRATION_SHADOW && $this->adapter->rendersHead()) {
            // Suppress the incumbent head so WPOS SEO owns the render.
            $this->adapter->takeoverRender();
        }

        if (function_exists('update_option')) {
            update_option(self::MODE_OPTION, $targetMode, false);
        }

        return [
            'migration_mode' => $targetMode,
            'adapter' => $this->adapter->id(),
            'reason' => $reason,
            'render_authority' => $targetMode !== ProviderInfo::MIGRATION_SHADOW ? 'agentseo' : 'incumbent',
        ];
    }

    private function subject(array $options): ?SubjectUrn
    {
        $raw = $options['subject_urn'] ?? null;
        if (!is_string($raw) || $raw === '') {
            // The tool passes its `selector` input object through as-is, so a
            // subject scoped as selector.subject_urn must resolve too.
            $selector = $options['selector'] ?? null;
            $raw = is_array($selector) ? ($selector['subject_urn'] ?? null) : null;
        }
        if (!is_string($raw) || $raw === '') {
            return null;
        }

        return SubjectUrn::parse($raw);
    }

    /**
     * Read the incumbent's resolved SEO for a subject and turn every set field
     * into a `set` change (provenance source = incumbent id at apply time).
     */
    private function readIncumbent(SubjectUrn $subject): ChangeSet
    {
        $state = $this->adapter->read($subject);
        $items = [];
        foreach (FieldId::cases() as $field) {
            if ($state->has($field)) {
                $items[] = new ChangeSetItem(
                    $field,
                    FieldIntent::set($state->get($field)),
                    'Imported from ' . $this->adapter->id(),
                );
            }
        }

        return new ChangeSet($items);
    }

    private function opts(ActorContext $ctx, string $mode, ?string $eventUlid): PlanOpts
    {
        return new PlanOpts(
            actor: $ctx,
            mode: $mode,
            eventUlid: $eventUlid,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function needsSubject(): array
    {
        return [
            'imported' => 0,
            'message' => 'Provide subject_urn to import a subject. Whole-site import requires a '
                . 'subject-enumeration backend (see integration remaining_work).',
        ];
    }
}
