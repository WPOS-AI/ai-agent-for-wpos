<?php
namespace WPOS\Chat;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * LEGACY — the entity-level transfer, no longer the migration path.
 *
 * Superseded by Chat\Migration, which clones a site's actual database and
 * actual wp-content instead of describing it. Nothing routes here any more:
 * Chat\Api::validateLicense and Chat\SettingsApi::setLicenseSecret both queue
 * Migration\CloneJob through Migration\Bridge.
 *
 * WHY IT WAS REPLACED RATHER THAN EXTENDED. Everything below asks WordPress
 * what it has — `WP_Query` for posts, `get_option` for settings, `get_terms`
 * for taxonomies — and rebuilds it through the same APIs on the other side.
 * That has a hard ceiling which is not a limit anyone chose: a site is only
 * ever as complete as the vocabulary of whoever wrote the exporter. Tables no
 * WordPress API enumerates were invisible — WooCommerce's orders and sessions,
 * Action Scheduler's queue, ACF's field store, an agency's own tables — and
 * the five WPOS tables it did carry were a hard-coded list. Users and comments
 * were excluded outright. Posts stopped at 10,000, table rows at 5,000, terms
 * at 5,000, options at 12 MB, and each of those was a TOTAL rather than a
 * batch, so a site past any of them could not be migrated at all.
 *
 * Adding categories to it would have meant a longer list with the same
 * ceiling. The replacement discovers both halves of a site instead — every
 * table from `information_schema`, every file from a walk of wp-content — so a
 * plugin nobody here has heard of is carried by construction.
 *
 * KEPT, AND NOT DELETED, for two reasons. Its export routes are what an OLDER
 * destination calls: a site still running the previous plugin version pastes a
 * key and reads this, and removing it would break migrations FROM every install
 * that has not updated. And `Transfer\Rewrite`, `Transfer\Archive` and the
 * relay routes behind it are still referenced by that path. It is dead code
 * from this install's point of view and a live contract from an older one's.
 *
 * ------------------------------------------------------------------------
 *
 * Full-site transfer — the WordPress half of a site licence key.
 *
 * Pasting a site licence key moves what WPOS holds for a site: its chats,
 * plans, connectors and settings, all of which live in WPOS's own database.
 * None of a WordPress site's OWN work is in there — the pages, the theme, the
 * menus, the images, the settings of every plugin on it are rows and files on
 * that server. So a key alone landed the destination with the history of the
 * work and none of the work.
 *
 * This is the other half, and it is now the WHOLE other half. The source site
 * exports itself; the destination becomes it. The backend carries the payload
 * between them (it is the only party that knows both sites and holds the
 * credential for each), which is why the export route is authenticated with the
 * site's MCP API key — the same credential the backend already uses to reach a
 * site for handoff pushes — and never with a browser session.
 *
 * WHAT CROSSES
 *
 *   posts, of every    page, post, product, event, form, template, block —
 *   registered type    whatever types the source's plugins invented, not a
 *                      hard-coded list. Title, content, excerpt, slug, status,
 *                      date, order, template, hierarchy, password, author
 *                      (matched by email), and ALL post meta.
 *   terms             every taxonomy: categories, tags, product categories —
 *                      and `nav_menu`, which is how menus exist at all.
 *   menus             the term, its items, what each item points at (re-pointed
 *                      through the post and term maps) and which theme slot it
 *                      sits in. Header and footer navigation, in other words.
 *   the theme         the stylesheet directory and its parent, zipped off the
 *                      source's own disk — so a premium or hand-built child
 *                      theme crosses, which installing by slug can never do —
 *                      then switched to. With `theme_mods`: logo, colours,
 *                      header image, layout, menu locations.
 *   plugins           the actual plugin FILES, zipped on the source and
 *                      unpacked here, then activated in the state they were in
 *                      there. Not a wordpress.org install by slug: that reaches
 *                      Elementor and misses Elementor Pro, ACF Pro and
 *                      everything else the site was really built on.
 *   the media library the attachment rows AND the files — original, every
 *                      generated size, the retained original — unpacked at the
 *                      same relative path so every URL in every page resolves.
 *                      Anything past the request's budget continues in the
 *                      background on cron.
 *   options           every setting on the site except this machine's identity
 *                      and credentials: site title, front page, permalinks,
 *                      widgets, sidebars, and the configuration of every plugin
 *                      installed on it.
 *   builder content   Elementor's kit, saved templates, headers, footers and
 *                      popups, and the options that point at them.
 *   WPOS's own work   snippets, components, templates, themes, widgets.
 *
 * WHAT DOES NOT, AND IS SAID OUT LOUD RATHER THAN HALF-DONE
 *
 *   - Users and roles. A user row is a credential; copying them would hand the
 *     destination's admin seat to the source's owner or overwrite it with an
 *     account nobody here can log into. Post authorship is matched to a local
 *     user by email where one exists.
 *   - Comments and orders. Records of things that happened to a different site,
 *     and the one class of data where a duplicate is a real-world mistake.
 *   - Licence keys belonging to the source's premium plugins and themes. The
 *     files come across; the seat was bought once and stays where it was.
 *   - This install's own identity: its url, its licence, its MCP key, its site
 *     id. A copy of those makes the destination claim to BE the source.
 *
 * WHAT IT DOES NOT DO: connect the destination. A transfer used to be run by
 * the same paste that applied a licence, so bringing a site's work to a new
 * domain also moved its licence and took the old domain off the dashboard —
 * one click, three consequences, none of them separable. The two are split:
 * this carries the site, and connecting is the account license key, pasted
 * afterwards on the Connect tab. See Chat\Api::validateLicense.
 *
 * @package WPOS
 */

use WPOS\Chat\Transfer\Archive;
use WPOS\Chat\Transfer\CodeInstaller;
use WPOS\Chat\Transfer\IdRemapper;
use WPOS\Chat\Transfer\Inventory;
use WPOS\Chat\Transfer\Job;
use WPOS\Chat\Transfer\ManualInstall;
use WPOS\Chat\Transfer\Media;
use WPOS\Chat\Transfer\Options;
use WPOS\Chat\Transfer\Rewrite;
use WPOS\Chat\Transfer\SourceRef;
use WPOS\Chat\Transfer\Terms;
use WPOS\Chat\Transfer\Themes;
use WPOS\Chat\Transfer\Triage;
use WPOS\Core\Edition;
use WPOS\Database\Schema;
use WPOS\Security\CodeValidator;
use WPOS\Elementor\PostMigrationRepair;

if (!defined('ABSPATH')) {
    exit;
}

class TransferApi {

    const REST_NAMESPACE = \WPOS\Core\LegacyProtocol::NS_V1;

    /** Hard ceilings. Past these it is a backup restore rather than a
     *  migration, and a request that tries to carry a 50k-post site fails
     *  slowly and unhelpfully instead of saying so. */
    const MAX_POSTS = 10000;
    const MAX_ROWS_PER_TABLE = 5000;

    /**
     * WHAT THIS ENGINE CANNOT CARRY, said before it runs and again after.
     *
     * The class note above has the full account; this is the same facts short
     * enough to put on a screen. It exists because a fallback that is invisible
     * is worse than no fallback: on the SQLite stack every WPOS trial sandbox
     * runs, Bridge::queue quietly hands off to this engine, the transfer
     * succeeds, and the user is shown the same "Migration finished" a full
     * clone gets — then finds no users, no comments, and a custom table their
     * plugin needed simply absent. Nothing on screen had said a narrower engine
     * ran, so the only available reading was that the migration was broken.
     *
     * TWO HALVES PER LIMIT, and the split is the design of the panel this
     * feeds. Five full sentences was a correct list nobody read: a block of
     * prose above a key field gets scrolled past, and a warning that is scrolled
     * past is not a warning. `label` is the scannable half — three or four
     * words, the thing itself — and it is what the screen shows by default;
     * `detail` is the reasoning, one disclosure away for whoever wants it.
     *
     * Built from the constants rather than written out beside them, so a
     * ceiling that moves cannot leave a sentence behind claiming the old one.
     *
     * @return array<int,array{label:string, detail:string}>
     */
    public static function engineLimits(): array {
        return [
            [
                'label'  => __('User accounts and roles', 'ai-agent-for-wpos'),
                'detail' => __('A user row is a credential, and copying one would hand over or overwrite the login here. Posts keep their author where the same email address already exists on this install.', 'ai-agent-for-wpos'),
            ],
            [
                'label'  => __('Comments and shop orders', 'ai-agent-for-wpos'),
                'detail' => __('They are records of things that happened to the other site, and duplicating them is a real-world mistake rather than a tidy-up.', 'ai-agent-for-wpos'),
            ],
            [
                'label'  => __('Tables no WordPress API lists', 'ai-agent-for-wpos'),
                'detail' => __('WooCommerce orders and sessions, Action Scheduler queues, ACF field stores, and any table a plugin or agency made for itself are not seen at all.', 'ai-agent-for-wpos'),
            ],
            [
                'label'  => sprintf(
                    /* translators: 1: maximum posts, 2: maximum rows per table. */
                    __('Size ceiling: %1$s posts, %2$s rows a table', 'ai-agent-for-wpos'),
                    number_format_i18n(self::MAX_POSTS),
                    number_format_i18n(self::MAX_ROWS_PER_TABLE)
                ),
                'detail' => __('A site past either cannot be carried by this engine at all — it stops rather than arriving half copied.', 'ai-agent-for-wpos'),
            ],
            [
                'label'  => __('Premium plugin and theme licences', 'ai-agent-for-wpos'),
                'detail' => __('The keys stay where they were bought. The plugin and theme files themselves do cross, and activate here as they were there.', 'ai-agent-for-wpos'),
            ],
        ];
    }

    /** Posts per request. The payload is relayed through the backend as one
     *  JSON body, and a body is the wrong shape for a whole site: an install
     *  with a builder keeps entire page layouts in post meta, so a thousand
     *  posts is tens of megabytes and a timeout on whichever hop is slowest.
     *  Paged, each hop stays small and a stall costs one page, not the site. */
    const POSTS_PER_PAGE = 200;

    /** How long the whole run may spend fetching FEATURED IMAGES one at a time
     *  from the source. Only reached when the source is too old to send a media
     *  manifest — on a current source the library crosses as files and this
     *  path is never entered. */
    const MEDIA_BUDGET_SECONDS = 60;
    const MEDIA_FETCH_TIMEOUT = 15;

    /** The plugin files are the largest thing that crosses and the slowest, so
     *  they get their own budget rather than sharing another.
     *
     *  It used to be five minutes, and five minutes was not a judgement about
     *  plugins — it was what a browser could be asked to wait. The transfer no
     *  longer happens in the browser's request (see Transfer\Job), so the
     *  ceiling can be what the job actually needs: a real site with WooCommerce
     *  and its extensions, Elementor Pro, ACF Pro and a page-builder library is
     *  a gigabyte of directories over somebody's office link, and the old
     *  budget ran out half way down that list and reported the rest as "the
     *  transfer ran out of time". What is left is a backstop against a run that
     *  never ends, not a schedule. */
    const PLUGIN_BUDGET_SECONDS = 1800;
    const PLUGIN_FETCH_TIMEOUT  = 120;

    /** One plugin, unpacked. Past this it is not a plugin, it is somebody's
     *  media library sitting in a plugin directory, and pulling it through a
     *  single HTTP request will fail on memory or on the host's upload limit
     *  rather than on anything this code can do about it. Named in `errors`. */
    const MAX_PLUGIN_BYTES = 209715200; // 200 MB

    /** How long a download token minted by an export stays good. Long enough
     *  for a slow destination to work through a dozen plugins and a media
     *  library, short enough that a payload left in a log is not a standing
     *  read of the source. */
    const DOWNLOAD_TOKEN_TTL = 7200; // 2 hours

    /** Where zips are built before being streamed, under uploads. */
    const WORK_DIR = Archive::WORK_DIR;

    /* ------------------------------------------------------------- progress */

    /**
     * Live progress of the import, readable while the import is still running.
     *
     * A migration is one POST that can take minutes, and for all of those
     * minutes the browser had nothing to show but the word "Migrating…". Users
     * read a screen that does not change as a screen that has died, and the one
     * thing they must not do — reload, and start a second run over a half-
     * cleared site — is exactly what a dead-looking screen invites.
     *
     * Written with `autoload = false` so it never rides on every page load, and
     * read by /transfer/status, which the onboarding screen polls alongside its
     * own request. Nothing depends on it: a poll that fails, a host that
     * serialises the two requests, an older plugin with no option at all — all
     * of them just leave the bar indeterminate.
     */
    const PROGRESS_OPTION = 'wpos_transfer_progress';

    /**
     * Where each stage sits on the bar, as [start, end] percentages.
     *
     * Weighted by how long each part actually TAKES rather than by how much it
     * carries: the plugins and the media are downloads over the network and own
     * most of the wall clock, while the terms and the options are a handful of
     * queries that would flash past at any width. A bar that spent 80% of its
     * travel on the fast half and then sat still on the slow one would be worse
     * than no bar.
     */
    private static function progressStages(): array {
        return [
            'preparing' => [0, 4],
            'plugins'   => [4, 30],
            'theme'     => [30, 38],
            'clearing'  => [38, 44],
            'content'   => [44, 74],
            'settings'  => [74, 80],
            'media'     => [80, 97],
            'finishing' => [97, 99],
            'done'      => [100, 100],
        ];
    }

    /** Stage, and how far into it, held between ticks so a tick can be cheap. */
    private static $progressStage = '';
    private static $progressDone  = 0;
    private static $progressTotal = 0;
    private static $progressWrote = 0.0;

    /**
     * Move to a stage, optionally with a count to work through.
     *
     * Always writes: a stage change is the part of the bar a user actually
     * reads (the label under it), so it must not be swallowed by the rate
     * limit that keeps the per-item ticks cheap.
     */
    public static function progress(string $stage, int $done = 0, int $total = 0): void {
        self::$progressStage = $stage;
        self::$progressDone  = max(0, $done);
        self::$progressTotal = max(0, $total);
        self::progressWrite(true);
    }

    /**
     * One more item of the current stage done.
     *
     * Rate-limited to one write a second. The alternative — an option write per
     * post — put a thousand extra queries into the middle of the slowest thing
     * this plugin does, to move a bar by a tenth of a pixel.
     */
    public static function progressTick(int $by = 1): void {
        if (self::$progressStage === '') {
            return;
        }
        self::$progressDone += $by;
        self::progressWrite(false);
    }

    /** The bar at 100, left behind for the poll that arrives after the POST. */
    public static function progressFinish(): void {
        self::progress('done', 1, 1);
    }

    /** What the polling screen reads. Null once it has gone stale. */
    public static function progressState(): ?array {
        $state = get_option(self::PROGRESS_OPTION);
        if (!is_array($state) || empty($state['updated'])) {
            return null;
        }
        /* Older than any transfer could still be running. A stale bar is worse
           than none: it reports a run that ended hours ago as live. */
        if (time() - (int) $state['updated'] > 3600) {
            return null;
        }
        return $state;
    }

    /**
     * The legacy bar, with the two things the screen could not work out itself.
     *
     * `label` because the client's stage map is per-engine and only this side
     * knows which engine wrote the row; `detail` because a bar with a fixed
     * label and a number that stalls on a slow item reads as a dead migration.
     * Both derived rather than stored, so a run already in flight when this
     * code was deployed gains them the moment this is the code answering.
     */
    private static function legacyProgress(?array $job = null): ?array {
        $state = self::progressState();
        if ($state === null) {
            return null;
        }

        /* WHICH RUN THIS READING BELONGS TO.
           The screen holds the bar against going backwards, and that rule had
           no idea when one migration ended and the next began — so a second
           attempt inherited the first one's high-water mark and drew its own
           early stages at the old number. That is how "Installing themes — 3 of
           3" came to be shown at 74%: the label was this run's, the percentage
           was the last one's.

           The start time alone is a second's resolution, so two runs beginning
           inside the same second would share an id and span each other exactly
           as before. Paired with `queued`, which is written when the job is
           created, so the two would have to collide on both. The clone path has
           a real job id and uses that. */
        $state['run'] = (string) ($job['started'] ?? '') . '-' . (string) ($job['queued'] ?? '');

        $stage = (string) ($state['stage'] ?? '');
        $done  = (int) ($state['done'] ?? 0);
        $total = (int) ($state['total'] ?? 0);

        $labels = [
            'preparing' => __('Getting ready', 'ai-agent-for-wpos'),
            'plugins'   => __('Installing plugins', 'ai-agent-for-wpos'),
            'theme'     => __('Installing themes', 'ai-agent-for-wpos'),
            'clearing'  => __('Clearing this install', 'ai-agent-for-wpos'),
            'content'   => __('Copying pages', 'ai-agent-for-wpos'),
            'settings'  => __('Copying settings', 'ai-agent-for-wpos'),
            'media'     => __('Copying images', 'ai-agent-for-wpos'),
            'finishing' => __('Finishing up', 'ai-agent-for-wpos'),
            'done'      => __('Done', 'ai-agent-for-wpos'),
        ];

        $state['engine'] = 'entity';
        $state['label']  = $labels[$stage] ?? __('Migrating', 'ai-agent-for-wpos');
        /* "1 of 1" on a one-step stage reads as a bar stuck at the start, so
           the count is only given where it counts whole things a person would
           recognise. */
        $state['detail'] = ($total > 1 && in_array($stage, ['content', 'plugins', 'media', 'theme'], true))
            ? sprintf(
                /* translators: 1: items done, 2: items total. */
                __('%1$s of %2$s', 'ai-agent-for-wpos'),
                number_format_i18n(min($done, $total)),
                number_format_i18n($total)
            )
            : '';

        /* SAME RULE AS THE CLONE: 100 means done, and only the `done` stage may
           say it. The bands already stop at 99, but a stage name this build
           does not know falls through to [0,0] and a future one could
           saturate — held here so the guarantee belongs to the endpoint rather
           than to each writer. */
        if ($stage !== 'done') {
            $state['percent'] = min(99, max(0, (int) ($state['percent'] ?? 0)));
        }

        return $state;
    }

    /** Clear the bar, so the next run does not start where the last one ended. */
    public static function progressReset(): void {
        self::$progressStage = '';
        self::$progressDone  = 0;
        self::$progressTotal = 0;
        self::$progressWrote = 0.0;
        delete_option(self::PROGRESS_OPTION);
    }

    private static function progressWrite(bool $force): void {
        $now = microtime(true);
        if (!$force && ($now - self::$progressWrote) < 1.0) {
            return;
        }
        self::$progressWrote = $now;

        $stages = self::progressStages();
        [$from, $to] = $stages[self::$progressStage] ?? [0, 0];

        $fraction = 0.0;
        if (self::$progressTotal > 0) {
            $fraction = min(1.0, self::$progressDone / self::$progressTotal);
        }

        update_option(self::PROGRESS_OPTION, [
            'stage'   => self::$progressStage,
            'done'    => self::$progressDone,
            'total'   => self::$progressTotal,
            'percent' => (int) round($from + ($to - $from) * $fraction),
            'updated' => time(),
        ], false);
    }

    /**
     * Seconds to wait before each retry of a failed page or media batch.
     * Triage decides; the filter is for a host that needs longer, and for the
     * tests, which cannot spend twenty seconds per refused page.
     *
     * @return array<int,int>
     */
    public static function retryDelays(): array {
        return array_map('intval', (array) apply_filters('wpos_transfer_retry_delays', Triage::retryDelays()));
    }

    /**
     * Which post types travel.
     *
     * Kept as a method on this class because filters and tests reference it;
     * the decision itself lives in Inventory, which is asked the same question
     * from five other places.
     */
    private static function postTypes(): array {
        return Inventory::postTypes();
    }

    /** The types THIS import is dealing with — read from the payload, which was
     *  built on the source where every plugin was running. See Inventory. */
    private static function typesInPlay(array $payload): array {
        return Inventory::typesInPlay($payload);
    }

    /** Kept for the filter's sake; the denylist in Inventory is what decides. */
    private static function optionIsExcluded(string $key): bool {
        return Inventory::optionIsExcluded($key);
    }

    /**
     * Snippet rows with their code readable by whoever receives them.
     *
     * @see Migration\Snippets — the same problem, stated in full, for the other
     *      engine.
     *
     * @param  array<int,array<string,mixed>> $rows raw rows from the table.
     * @return array<int,array<string,mixed>>
     */
    private static function decryptSnippetRows(array $rows): array {
        foreach ($rows as $i => $row) {
            if (!is_array($row) || (int) ($row['is_encrypted'] ?? 0) !== 1) {
                continue;
            }
            if ((string) ($row['language'] ?? '') !== 'php') {
                continue;
            }

            /* JUDGED BY THE HASH, not by emptiness — Migration\Snippets::readable
               carries the whole reason. In short: foreign ciphertext sometimes
               decrypts to non-empty GARBAGE rather than to '', so an emptiness
               check ships rubbish as if it were the source's code.

               A row that fails is left exactly as it is. Sending an empty (or
               garbage) snippet would replace an unreadable row with a blank one
               and destroy the last copy of the ciphertext — the only thing that
               could still be recovered if the salts turn up. The destination
               reports it as a snippet that did not run. */
            if (!Migration\Snippets::readable(
                (string) ($row['code'] ?? ''),
                (string) ($row['code_hash'] ?? '')
            )) {
                continue;
            }

            $plain = Security::decrypt((string) ($row['code'] ?? ''));

            $rows[$i]['code']         = $plain;
            $rows[$i]['is_encrypted'] = 0;
        }

        return $rows;
    }

    /**
     * The plugin tables copied wholesale, and the columns NOT to copy from each
     * (auto-increment keys, which the destination assigns itself).
     *
     * Chosen for being self-contained: every one of these is keyed on its own id
     * and referenced by name or slug, so its rows mean the same thing on another
     * install. Deliberately absent are the log tables (snippet runs, errors) —
     * history of a machine, not work — and the tables keyed on POST ids (widget
     * revisions, the SEO link graph), which would point at posts that do not
     * exist on the destination.
     */
    private static function tableMap(): array {
        return [
            'snippets'   => Schema::TABLE_SNIPPETS,
            'components' => Schema::TABLE_COMPONENTS,
            'templates'  => Schema::TABLE_TEMPLATES,
            'themes'     => Schema::TABLE_THEMES,
            'widgets'    => Schema::TABLE_WIDGETS,
        ];
    }

    /** Same deferral every other API class here uses — routes cannot be added
     *  before rest_api_init, and Plugin::init runs earlier than that. */
    public static function registerRoutesOnInit(): void {
        add_action('rest_api_init', [self::class, 'registerRoutes']);
        /* The media library finishes in the background when it is larger than
           one request. Registered here rather than on activation because the
           hook has to exist on EVERY load for cron to be able to call it. */
        add_action(Media::CRON_HOOK, [Media::class, 'runQueue']);
        /* And the migration itself, which no longer runs inside the browser's
           request — see Transfer\Job. Same reasoning for registering it here:
           cron can only fire a hook that exists on the load it runs in. */
        add_action(Job::CRON_HOOK, [Job::class, 'runFromCron']);

        /* WORDPRESS'S OWN "SESSION EXPIRED" BOX, HELD OFF FOR THE LENGTH OF A
         * MIGRATION.
         *
         * `wp_auth_check` reports on every heartbeat whether this browser is
         * still signed in, and the admin footer turns a `false` into a modal
         * over the top of whatever the operator was doing. Half way through a
         * clone that answer is momentarily and unavoidably false: `db_swap`
         * replaces `wp_users` and `wp_usermeta` in a single rename, and the
         * account the cookie names does not exist again until `db_reclaim`
         * puts it back a tick later. Finalise::restoreSessions is what makes
         * that a gap of seconds rather than the rest of the run — but a
         * heartbeat landing inside it still drew a login box over a migration
         * that was working, told the operator their session was gone, and
         * invited them to reload the one screen holding the progress.
         *
         * So while a run is in flight the answer is held at `true`. It is not
         * a lie about a permission — nothing here grants anything, and every
         * request is still authorised on its own merits — it is a refusal to
         * interrupt somebody watching a migration with a question that will
         * have answered itself by the time they read it. */
        add_filter('heartbeat_send', [self::class, 'holdAuthCheck'], 99);
        add_filter('heartbeat_nopriv_send', [self::class, 'holdAuthCheck'], 99);
        add_filter('wp_auth_check_load', [self::class, 'holdAuthCheckLoad'], 99);
    }

    /** Whether this install is part way through a migration of its own. */
    private static function migrationInFlight(): bool {
        if (Migration\CloneJob::inFlight()) {
            return true;
        }
        $legacy = Job::state();
        return is_array($legacy) && in_array((string) ($legacy['state'] ?? ''), ['queued', 'running'], true);
    }

    /**
     * Answer every heartbeat's auth check with "still signed in" while a
     * migration is running here. See registerRoutesOnInit.
     *
     * @param mixed $response
     * @return mixed
     */
    public static function holdAuthCheck($response) {
        if (is_array($response) && self::migrationInFlight()) {
            $response['wp-auth-check'] = true;
        }
        return $response;
    }

    /**
     * And do not even load the modal onto a page opened during a run.
     *
     * @param mixed $show
     * @return mixed
     */
    public static function holdAuthCheckLoad($show) {
        return self::migrationInFlight() ? false : $show;
    }

    public static function registerRoutes(): void {
        register_rest_route(self::REST_NAMESPACE, '/transfer/export', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [self::class, 'exportContent'],
            'permission_callback' => [self::class, 'authorizeMcpKey'],
            'args'                => [
                /* Paging, and it is what lets a real site cross. Absent, this
                   answers with the first page and the totals, which is exactly
                   what an older destination expects. */
                'offset' => ['required' => false, 'type' => 'integer'],
                'limit'  => ['required' => false, 'type' => 'integer'],
            ],
        ]);

        /* The plugin files, one directory per request.
         *
         * NOT behind the MCP key, and it cannot be: the destination is the
         * caller here and the MCP key is a credential only the backend holds.
         * Nor can the zips ride in the export payload — a 200 MB plugin
         * base64'd into a JSON body the backend relays is three copies of it in
         * memory on three machines.
         *
         * The credential is a token minted BY the export, naming the exact
         * slugs that export listed and expiring in two hours. So this route
         * can only ever hand out plugin directories that a holder of the MCP
         * key has just asked for, which is the same authority one step removed. */
        register_rest_route(self::REST_NAMESPACE, '/transfer/plugin', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [self::class, 'downloadPlugin'],
            'permission_callback' => '__return_true',
            'args'                => [
                'slug' => ['required' => true, 'type' => 'string'],
                /* NOT required, and the difference is the whole feature.
                   There are two callers with two credentials: the destination
                   with a download token, and the BACKEND with the MCP key,
                   which is how the files get across when the two WordPresses
                   cannot reach each other — the ordinary case. Marked required,
                   WordPress rejected the backend's call with a 400 for a
                   missing parameter before any of this class ran, so every
                   plugin failed with "the source site refused the download"
                   while the source had refused nothing. The callback decides
                   which credential it got; this list must not pre-empt it. */
                'token' => ['required' => false, 'type' => 'string'],
            ],
        ]);

        /* Everything else that crosses as files: the theme directory, and the
         * media library in batches.
         *
         * A separate route from /transfer/plugin rather than a parameter on it,
         * because the two have different shapes — a theme is one directory
         * name, a media batch is a list of a hundred paths, and a list of a
         * hundred paths does not belong in a query string. POST is accepted for
         * that reason; GET stays for the theme, which is one slug.
         *
         * Same two credentials as the plugin route, and the same reasoning. */
        register_rest_route(self::REST_NAMESPACE, '/transfer/asset', [
            'methods'             => ['GET', 'POST'],
            'callback'            => [self::class, 'downloadAsset'],
            'permission_callback' => '__return_true',
            'args'                => [
                'kind'  => ['required' => false, 'type' => 'string'],
                'ref'   => ['required' => false, 'type' => 'string'],
                'token' => ['required' => false, 'type' => 'string'],
            ],
        ]);

        /* What is still arriving.
         *
         * A media library too big for one request finishes on cron, which means
         * a user can be looking at a complete site with some images missing and
         * no way to tell "still copying" from "did not come". This says which. */
        register_rest_route(self::REST_NAMESPACE, '/transfer/status', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [self::class, 'transferStatus'],
            'permission_callback' => [self::class, 'authorizeStatus'],
            'args'                => [
                /* The third credential, and the only one that survives the
                   swap. See authorizeStatus. */
                'token' => ['required' => false, 'type' => 'string'],
            ],
        ]);

        /* The worker. Whoever calls this DOES the migration, in a request of
         * its own with no browser waiting on it — see Transfer\Job for why the
         * work left the licence screen's POST.
         *
         * The credential is the job's own one-time token, not a session and not
         * the MCP key. It has to be: the ordinary caller is this site making a
         * loopback request to itself, which carries no cookies, and the token
         * is minted per job and destroyed when the job ends, so it opens
         * exactly one migration that somebody with `manage_options` has already
         * asked for. */
        register_rest_route(self::REST_NAMESPACE, '/transfer/run', [
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => [self::class, 'runTransferJob'],
            'permission_callback' => '__return_true',
            'args'                => [
                'token' => ['required' => false, 'type' => 'string'],
            ],
        ]);

        /* Signing the operator back in, for the one migration shape that cannot
         * keep them signed in. See transferRelogin — the credential is the same
         * run token, which is why this is `__return_true` like the runner. */
        register_rest_route(self::REST_NAMESPACE, '/transfer/relogin', [
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => [self::class, 'transferRelogin'],
            'permission_callback' => '__return_true',
            'args'                => [
                'token' => ['required' => false, 'type' => 'string'],
            ],
        ]);
    }

    /**
     * Backend-only. The MCP API key is what the backend already holds for a site
     * and uses to reach it; a browser session is deliberately NOT accepted,
     * because this route hands out the site's whole content in one response.
     */
    public static function authorizeMcpKey(\WP_REST_Request $request) {
        // The site MCP bridge injects the MCP key into nested requests; this
        // route hands out the whole site and is for the WPOS backend only.
        if (\WPOS\SiteMcp\RestBridge::inBridgeCall()) {
            return new \WP_Error('wpos_transfer_unauthorized', __('Invalid MCP API key.', 'ai-agent-for-wpos'), ['status' => 401]);
        }

        $provided = (string) $request->get_header('X-MCP-API-Key');
        $expected = (string) Security::getMcpApiKey();

        if ($expected === '' || $provided === '' || !hash_equals($expected, $provided)) {
            return new \WP_Error(
                'wpos_transfer_unauthorized',
                __('Invalid MCP API key.', 'ai-agent-for-wpos'),
                ['status' => 401]
            );
        }
        return true;
    }

    /**
     * The status route takes either credential, because both callers are
     * legitimate: the backend with the MCP key, and this site's own admin
     * screen, which is the one actually watching the progress bar.
     */
    public static function authorizeStatus(\WP_REST_Request $request) {
        if (current_user_can('manage_options')) {
            return true;
        }

        /* AND THE JOB'S OWN RUN TOKEN, which is the credential this route needs
         * for the one minute of a migration when the other two cannot work.
         *
         * A clone replaces `wp_users` and `wp_usermeta`. Finalise puts the
         * operator's account and their session back a tick later, but a REST
         * nonce is hashed over the user id as well as the session token — and
         * where the migrated site already owned that login, the operator comes
         * back under a different id and their nonce can never verify again.
         * The poll then answered 403 to the one screen watching the migration,
         * which froze the bar at whatever it last read (~35%, the swap) over a
         * run that went on to finish perfectly.
         *
         * The token is minted per job, lives in a secret-named file under
         * uploads, dies with the run, and already authorises `/transfer/run` —
         * which performs the migration. A read of how far it has got is
         * strictly less than that. It only ever reaches a browser that held
         * `manage_options` here at the moment the job was queued, because
         * that is the only way to have been handed it. */
        /* Header first, and the query parameter only as the fallback: a token in
           a URL is a token in the access log, in the referrer and in the
           browser's history, and this one is live for the length of a run. The
           screen sends the header; the parameter stays for anything hand-rolled
           and for a `?rest_route=` form that cannot set one. */
        $token = (string) $request->get_header('X-WPOS-Transfer-Token');
        if ($token === '') {
            $token = (string) $request->get_param('token');
        }

        /* EITHER ENGINE'S TOKEN. The two run one migration each and the screen
           polls the same route for both, so asking only the clone meant an
           entity run — the engine every trial sandbox uses — spent its whole
           length answering 401 to the one screen watching it. */
        if (Migration\CloneJob::tokenMatches($token) || Transfer\Job::tokenMatches($token)) {
            return true;
        }

        return self::authorizeMcpKey($request);
    }

    /**
     * Whether this caller may be handed the run token in a status answer.
     *
     * authorizeStatus lets three callers in; only two of them may leave with
     * the token. The admin screen needs it to kick a job nothing else started,
     * and a caller who presented it already holds it. The MCP key does NOT get
     * it: with Finalise's relogin ticket the clone token opens
     * /transfer/relogin, so key → status → token → relogin would be the agent
     * minting itself an administrator session — and nothing on the key's side
     * of the wire reads this route, let alone kicks a job from it.
     */
    private static function callerMayHoldRunToken(\WP_REST_Request $request): bool {
        if (current_user_can('manage_options')) {
            return true;
        }

        $token = (string) $request->get_header('X-WPOS-Transfer-Token');
        if ($token === '') {
            $token = (string) $request->get_param('token');
        }

        return Migration\CloneJob::tokenMatches($token) || Transfer\Job::tokenMatches($token);
    }

    /**
     * Sign the operator back in after a migration that could not keep them in.
     *
     * The last resort, and it fires for one case: the migrated site already had
     * a user with the operator's login, so their account had to be recreated
     * under another name and no cookie naming the old one can validate again.
     * Everything else is covered upstream — the password hash, the session
     * token and, where the id was free, the id itself.
     *
     * Credential: the job's run token, and a single-use ticket that Finalise
     * left behind naming the id the operator ended up with. Both are required,
     * both are destroyed here, and the ticket expires within the hour.
     *
     * The fresh REST nonce goes back in the response because the old one is
     * dead the moment the id changes — without it the screen signs in and then
     * has every subsequent request refused, which is the same dead end one step
     * further along.
     */
    public static function transferRelogin(\WP_REST_Request $request) {
        if (!Migration\CloneJob::tokenMatches((string) $request->get_param('token'))) {
            return new \WP_Error(
                'wpos_transfer_unauthorized',
                __('Invalid migration token.', 'ai-agent-for-wpos'),
                ['status' => 403]
            );
        }

        $userId = Migration\Finalise::claimReloginTicket();
        if ($userId <= 0) {
            /* No ticket is the ordinary case, not a failure: it means the
               operator was never signed out, so there is nothing to redeem. */
            return new \WP_REST_Response(['ok' => false, 'reason' => 'no_ticket'], 200);
        }

        wp_set_current_user($userId);

        /* THE COOKIE THIS REQUEST IS ABOUT TO SET, PUT WHERE `wp_create_nonce`
           WILL LOOK FOR IT.
           A nonce is hashed over the id and the SESSION TOKEN, and the token is
           read back out of `$_COOKIE` — which still holds the dead cookie this
           request arrived with, because `wp_set_auth_cookie` sends a header and
           does not touch the superglobal. Minted from that, the nonce would be
           hashed over a session the browser is about to stop having, and every
           request made with it would be refused: the exact failure this route
           exists to end, moved one step later. */
        add_action('set_logged_in_cookie', static function ($cookie) {
            $_COOKIE[LOGGED_IN_COOKIE] = $cookie;
        });

        wp_set_auth_cookie($userId, true);

        $user = get_userdata($userId);

        return new \WP_REST_Response([
            'ok'    => true,
            'user'  => $userId,
            'login' => $user instanceof \WP_User ? (string) $user->user_login : '',
            /* Created AFTER wp_set_current_user, so it is hashed over the id
               and session this response has just handed the browser. */
            'nonce' => wp_create_nonce('wp_rest'),
        ], 200);
    }

    /** Whether the media library is still arriving, and how much of it. */
    public static function transferStatus(\WP_REST_Request $request): \WP_REST_Response {
        /* THE SCREEN STILL POLLS THIS ROUTE, and the work no longer happens
         * behind it.
         *
         * The migration engine was replaced (see Chat\Migration), so a pasted
         * key now queues a CloneJob that reports on /migrate/status. The
         * licence screen is a built bundle that polls THIS endpoint, and the
         * legacy job it asks about is never created any more — so the bar sat
         * at 0% for the entire length of a migration that was running
         * perfectly well underneath it. That is the same class of bug the
         * async rework existed to kill: work happening, screen saying nothing.
         *
         * So when a clone is in flight, this answers about the clone, mapped
         * into the shape the screen already understands. The bundle can be
         * rebuilt to read /migrate/status directly and get the richer detail;
         * until it is, nobody watches a stuck bar. */
        /* WHICH JOB THIS SCREEN IS WATCHING, when both engines can leave a
         * record behind. A clone that is still going always wins. A FINISHED
         * clone only wins if no legacy run has started since — otherwise a site
         * that failed the clone (an unsupported database) and then succeeded on
         * the fallback would go on being told about the failure for ever, which
         * is precisely the contradiction of "Migration finished" printed above
         * an error. */
        $clone  = Migration\CloneJob::read();
        $legacy = Job::state();

        $mayHoldToken = self::callerMayHoldRunToken($request);
        if (!$mayHoldToken && $legacy !== null) {
            $legacy['token'] = '';
        }

        if ($clone !== null && $legacy !== null
            && !in_array($clone['state'], ['queued', 'running'], true)
            && (int) $legacy['updated'] >= (int) $clone['updated']) {
            $clone = null;
        }

        if ($clone !== null) {
            $view = Migration\CloneJob::publicView($clone);

            return new \WP_REST_Response([
                'media'       => ['pending' => 0, 'total' => 0],
                'interrupted' => null,
                'progress'    => [
                    'stage'   => (string) $view['stage'],
                    /* NAMED BY THE SERVER, not looked up on the screen. The
                       client kept its own stage → sentence map, and that map
                       was written for the entity-level engine: none of the
                       clone's stage names are in it, so every minute of a real
                       migration was captioned with the fallback word
                       "Migrating". Only this side knows which engine ran. */
                    'label'   => (string) $view['label'],
                    /* And the line that actually moves — CloneJob::stageDetail. */
                    'detail'  => (string) $view['detail'],
                    'engine'  => 'clone',
                    /* WHICH RUN THIS READING BELONGS TO — see the same field on
                       the legacy branch below. */
                    'run'     => (string) $view['id'],
                    'done'    => (int) $view['files']['done'],
                    'total'   => (int) $view['files']['total'],
                    'percent' => (int) $view['percent'],
                    'updated' => (int) $view['updated'],
                ],
                'job'         => [
                    'state'   => (string) $view['state'],
                    'mode'    => (string) $view['mode'],
                    /* Which engine carried it, so the ending can say whether
                       anything was left behind. The clone leaves nothing —
                       every table and every file crosses by construction — so
                       its limit list is empty rather than absent. */
                    'engine'  => 'clone',
                    'limits'  => [],
                    'ran'     => $view['state'] === 'done' ? true : ($view['state'] === 'failed' ? false : null),
                    'message' => (string) ($view['errors'] ? end($view['errors']) : $view['label']),
                    'summary' => [
                        'stage'   => (string) $view['label'],
                        'tables'  => (int) $view['database']['tables_done'],
                        'rows'    => (int) $view['database']['rows'],
                        'files'   => (int) $view['files']['done'],
                        'percent' => (int) $view['percent'],
                    ],
                    'queued'  => 0,
                    'started' => (int) $view['started'],
                    'updated' => (int) $view['updated'],
                    /* The screen kicks a job neither loopback nor cron
                       started, and it needs the token to do it.
                       RUNNING COUNTS, not just queued. A clone hands each tick
                       on to the next by posting to itself, and that hand-off is
                       the thing most likely to be lost on the hosts this
                       fallback exists for — a job that stalls therefore stalls
                       at `running`, which is exactly when the token was being
                       withheld. Held back only once the job is over, where
                       there is nothing left to start.
                       Reaching this line means an administrator, a token
                       holder or the backend — and the backend's key is the one
                       that must not leave with it: see callerMayHoldRunToken. */
                    'token'   => $mayHoldToken && in_array($view['state'], ['queued', 'running'], true)
                        ? (string) $clone['token']
                        : '',
                ],
                'clone'       => $view,
            ], 200);
        }

        return new \WP_REST_Response([
            'media'       => Media::status(),
            'interrupted' => self::transferInterrupted(),
            /* The import that is running RIGHT NOW, for the screen that is
               waiting on it. Null when nothing is (or when the plugin that
               wrote it predates this field) — the caller draws an
               indeterminate bar rather than guessing at a number. */
            'progress'    => self::legacyProgress($legacy),
            /* The run itself: queued, running, done, failed — and the summary
               once it has one. This is where the licence screen now reads the
               ending it used to read from its own POST, which is what the
               proxy was cutting off at 504.

               NAMED AS THE NARROWER ENGINE, with what it could not carry. This
               is the path a WPOS trial sandbox always takes — SQLite, so the
               clone cannot run — and it used to report its ending in exactly
               the words a full clone reports one. */
            'job'         => $legacy === null ? null : $legacy + [
                'engine' => 'entity',
                'limits' => self::engineLimits(),
            ],
        ], 200);
    }

    /**
     * Run the queued migration. Answers only when the whole thing is over,
     * which is exactly why nothing waits on it — see Transfer\Job::dispatch.
     */
    public static function runTransferJob(\WP_REST_Request $request): \WP_REST_Response {
        /* THE BROWSER'S KICK, and on a good many hosts it is the only starter
         * that works.
         *
         * A clone is dispatched three ways — a non-blocking loopback POST,
         * WP-Cron, and the screen kicking the run route itself. The first two
         * both fail on a container whose published port is not the port it
         * listens on: `rest_url()` inside it says `http://localhost:10005`,
         * which the container resolves to ITSELF on a port nothing is bound to,
         * and WP-Cron's spawn is the same request by another name. That leaves
         * the browser, which can reach the site because it is looking at it.
         *
         * The screen kicks THIS route, because it is a built bundle that
         * predates /migrate/run. Left alone, it would kick a legacy job that
         * does not exist while the real one sat at `queued` for ever — which is
         * exactly what it did: a job with `attempts: 0` and a bar at 0%.
         *
         * So a clone in flight is what gets run. */
        $token = (string) $request->get_param('token');

        /* IN FLIGHT, not merely on disk. A finished clone's record is kept
           for a day, and a clone that handed off to the entity engine (see
           CloneJob::finish) is followed by a legacy job on the same site —
           routing every kick to a clone that only answers "already finished"
           would leave that job to cron alone. */
        $clone = Migration\CloneJob::read();
        if ($clone !== null && in_array((string) $clone['state'], ['queued', 'running'], true)) {
            $outcome = Migration\CloneJob::run($token);
            return new \WP_REST_Response([
                'ran'     => (bool) $outcome['ran'],
                'message' => (string) $outcome['message'],
                'state'   => (string) $outcome['state'],
            ], 200);
        }

        $outcome = Job::run($token);
        return new \WP_REST_Response([
            'ran'     => (bool) $outcome['ran'],
            'message' => (string) $outcome['message'],
        ], 200);
    }

    /**
     * Everything this site is, as one payload — or one page of one.
     *
     * The manifests (terms, tables, plugins, theme, media, options) ride on the
     * FIRST page only. They describe the site rather than a page of it, and
     * repeating them on every page would multiply the largest part of the
     * payload by the number of pages.
     */
    public static function exportContent(\WP_REST_Request $request): \WP_REST_Response {
        global $wpdb;

        $offset = max(0, (int) $request->get_param('offset'));
        $limit  = (int) $request->get_param('limit');
        $limit  = $limit > 0 ? min($limit, self::POSTS_PER_PAGE) : self::POSTS_PER_PAGE;
        $first  = $offset === 0;

        /* `no_found_rows` is off, which is why this can tell a complete export
           from a truncated one: it used to ask for MAX_POSTS and report how many
           came back. A source with 600 pages produced a 500-page payload
           described as 500 pages, the destination wiped itself to receive it,
           and the run reported success while 100 pages ceased to exist anywhere
           the user could reach. Counting costs one extra query and is what makes
           `complete` below mean anything. */
        $postStatuses = ['publish', 'draft', 'pending', 'private', 'future', 'inherit'];
        $query = new \WP_Query([
            'post_type'      => self::postTypes(),
            'post_status'    => $postStatuses,
            'posts_per_page' => $limit,
            'offset'         => $offset,
            'orderby'        => 'ID',
            'order'          => 'ASC',
            'ignore_sticky_posts' => true,
        ]);
        $totalPosts = (int) $query->found_posts;

        $posts = [];
        foreach ($query->posts as $post) {
            $posts[] = self::exportPost($post);
        }

        $payload = [
            'version'    => 3,
            'site_url'   => home_url(),
            'pagination' => [
                'offset'   => $offset,
                'limit'    => $limit,
                'returned' => count($posts),
                'total'    => $totalPosts,
                'has_more' => ($offset + count($posts)) < min($totalPosts, self::MAX_POSTS),
            ],
            'posts'      => $posts,
        ];

        if (!$first) {
            /* A continuation page. Posts and nothing else — the destination
               already holds the manifests from page one, and sending them again
               would be the largest part of the payload repeated per page. */
            return new \WP_REST_Response($payload, 200);
        }

        $tables      = [];
        $tableTotals = [];
        foreach (self::tableMap() as $key => $table) {
            $name = $wpdb->prefix . $table;
            // A table only exists if that feature was ever used here.
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $name)) !== $name) {
                continue;
            }
            // Counted for the same reason as the posts: a LIMIT that silently
            // drops rows is only safe if the other side can see it happened.
            $tableTotals[$key] = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $name));
            $rows = $wpdb->get_results(
                $wpdb->prepare('SELECT * FROM %i LIMIT %d', $name, self::MAX_ROWS_PER_TABLE),
                ARRAY_A
            );
            $rows = is_array($rows) ? $rows : [];

            /* SNIPPET CODE IS THE ONE VALUE THAT DOES NOT TRAVEL.
             *
             * Every other column here means the same thing wherever it lands.
             * `code` does not: an encrypted PHP snippet is ciphertext under
             * THIS site's `AUTH_KEY`, and no migration carries `wp-config.php`.
             * Copied as-is it decrypts to an empty string on the destination,
             * fails its own integrity check, and silently stops running — which
             * on a WPOS-built site means the custom post types behind its admin
             * menus and the hooks that draw its header and footer just are not
             * there any more.
             *
             * So it goes as PLAINTEXT with `is_encrypted` told the truth. The
             * destination re-encrypts under its own key on arrival (see
             * importTable); an OLDER destination that does not know to, stores
             * it in the clear — where it still runs, which is the outcome that
             * matters and is strictly better than the row it used to get.
             *
             * Nothing is stored unencrypted at this end: the value is decrypted
             * into the payload, which is the same authenticated hop already
             * carrying every option and every page on the site. */
            if ($key === 'snippets') {
                $rows = self::decryptSnippetRows($rows);
            }

            $tables[$key] = $rows;
        }

        $terms = Terms::export();
        $media = Media::manifest();

        /* What was left behind, named. The destination refuses to replace itself
           on an incomplete payload (see importPayload), so this is not advisory
           — it is the interlock that stops a partial export becoming a partial
           site. Media and options are NOT in it: they are best-effort by
           design, they are reported separately, and refusing to migrate a site
           because one 300 MB video will not fit would be the wrong trade. */
        $truncated = [];
        if ($totalPosts > self::MAX_POSTS) {
            $truncated['posts'] = ['exported' => self::MAX_POSTS, 'total' => $totalPosts];
        }
        foreach ($tableTotals as $key => $total) {
            if ($total > count($tables[$key])) {
                $truncated[$key] = ['exported' => count($tables[$key]), 'total' => $total];
            }
        }
        if ($terms['total'] > count($terms['items'])) {
            $truncated['terms'] = ['exported' => count($terms['items']), 'total' => $terms['total']];
        }

        /* Where this site's media lives, relative to home_url. Used by the URL
           rewrite on the other side — see Transfer\Rewrite. */
        $uploads     = wp_upload_dir();
        $uploadsPath = str_replace(rtrim(home_url(), '/'), '', (string) ($uploads['baseurl'] ?? ''));

        $payload += [
            'uploads_path' => $uploadsPath !== '' ? $uploadsPath : '/wp-content/uploads',
            'wp_version'   => get_bloginfo('version'),
            /* Every type in play HERE, where every plugin is running. The
               destination cannot work this out for itself: it asks in a request
               where the plugins were activated seconds ago and their `init` has
               already been and gone. */
            'post_types'   => self::postTypes(),
            'terms'        => $terms,
            'tables'       => $tables,
            /* The plugins and the theme, as catalogues plus one token that
               opens all of them. Listed rather than fetched: this response has
               to stay a JSON body the backend can relay, and the files are
               hundreds of megabytes. */
            'plugins'      => self::exportPluginCatalogue(),
            'themes'       => Themes::export(),
            'media'        => $media,
            'options'      => Options::export(),
            'counts'       => [
                'posts'   => $totalPosts,
                'terms'   => count($terms['items']),
                'tables'  => array_map('count', $tables),
                'media'   => $media['total_files'],
            ],
            /* What EXISTS, next to what was sent. `counts` alone described the
               payload and so could never disagree with itself. */
            'totals'    => ['posts' => $totalPosts, 'tables' => $tableTotals, 'terms' => $terms['total']],
            'complete'  => empty($truncated),
            'truncated' => $truncated,
        ];

        return new \WP_REST_Response($payload, 200);
    }

    /**
     * One post, with everything that makes it what it is.
     *
     * `author` is an email rather than an id on purpose. Ids mean nothing on
     * another install and users do not cross (a user row is a credential); an
     * email is the one identifier that can be matched against whoever already
     * has an account on the destination, and falls back cleanly when nobody
     * does.
     */
    private static function exportPost(\WP_Post $post): array {
        $thumbId = get_post_thumbnail_id($post->ID);
        $author  = get_userdata((int) $post->post_author);

        return [
            'source_id'      => (int) $post->ID,
            'parent'         => (int) $post->post_parent,
            'type'           => $post->post_type,
            'status'         => $post->post_status,
            'title'          => $post->post_title,
            'name'           => $post->post_name,
            'content'        => $post->post_content,
            'excerpt'        => $post->post_excerpt,
            'menu_order'     => (int) $post->menu_order,
            'date'           => $post->post_date,
            'date_gmt'       => $post->post_date_gmt,
            'password'       => (string) $post->post_password,
            'comment_status' => (string) $post->comment_status,
            'ping_status'    => (string) $post->ping_status,
            'mime_type'      => (string) $post->post_mime_type,
            'guid'           => (string) $post->guid,
            'author'         => $author ? (string) $author->user_email : '',
            'template'       => get_page_template_slug($post->ID) ?: '',
            /* Kept for a destination that cannot take the media library — the
               source may be running a build that has no manifest to send. When
               the library does cross, `_thumbnail_id` in the meta is re-pointed
               through the id map instead and this is never fetched. */
            'featured_image' => $thumbId ? wp_get_attachment_url($thumbId) : '',
            /* Protected keys (_edit_lock, _edit_last) are this install's
               bookkeeping and are re-derived on the other side; everything else
               is the page's own configuration — builder data, SEO fields, ACF —
               and has to travel. */
            'meta'           => self::exportPostMeta($post->ID),
            'terms'          => Terms::exportForPost((int) $post->ID, (string) $post->post_type),
        ];
    }

    /** Post meta minus the keys that describe this install rather than the post. */
    private static function exportPostMeta(int $postId): array {
        $skip = Inventory::skippedPostMeta();
        $out  = [];
        foreach (get_post_meta($postId) as $key => $values) {
            if (in_array($key, $skip, true)) {
                continue;
            }
            // Stored serialized; get_post_meta returns raw strings here, and
            // update_post_meta re-serializes, so unserialize once on the way in.
            $out[$key] = array_map(static function ($v) {
                return maybe_unserialize($v);
            }, (array) $values);
        }
        return $out;
    }

    /**
     * Every plugin installed here, and one token that will serve their files.
     *
     * The token is minted with the exact slug list beside it, so the download
     * route below can only ever hand out a directory that appeared in THIS
     * export. Without that pairing the route would take any slug a caller
     * invented, and "zip the directory named in the query string" under
     * wp-content/plugins is one traversal away from being a file read of the
     * whole install.
     *
     * This plugin is not in the list. Overwriting the files of the code that is
     * mid-request executing them is the one install that cannot be made safe,
     * and the destination has its own copy already — it is the thing running
     * the import.
     */
    private static function exportPluginCatalogue(): array {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $selfSlug = dirname(WPOS_BASENAME);
        $items    = [];

        foreach (get_plugins() as $file => $data) {
            $slug = dirname($file);
            /* A single-file plugin ("hello.php") has no directory to zip.
               Rare, tiny, and always a wordpress.org one-liner — named in the
               payload so the destination can report it rather than dropped. */
            $isSingleFile = ($slug === '.' || $slug === '');
            if (!$isSingleFile && $slug === $selfSlug) {
                continue;
            }

            $path = WP_PLUGIN_DIR . '/' . ($isSingleFile ? $file : $slug);
            $items[] = [
                'file'           => $file,
                'slug'           => $isSingleFile ? $file : $slug,
                'single_file'    => $isSingleFile,
                'name'           => (string) ($data['Name'] ?? $slug),
                'version'        => (string) ($data['Version'] ?? ''),
                'active'         => is_plugin_active($file),
                'network_active' => is_multisite() && is_plugin_active_for_network($file),
                'bytes'          => self::directoryBytes($path),
            ];
        }

        return [
            'download_url' => rest_url(self::REST_NAMESPACE . '/transfer/plugin'),
            'token'        => self::mintDownloadToken(wp_list_pluck($items, 'slug')),
            'expires_in'   => self::DOWNLOAD_TOKEN_TTL,
            'items'        => $items,
        ];
    }

    /** Bytes on disk, so the destination can refuse an oversized plugin before
     *  spending five minutes discovering it cannot hold one. */
    private static function directoryBytes(string $path): int {
        if (is_file($path)) {
            return (int) @filesize($path);
        }
        if (!is_dir($path)) {
            return 0;
        }
        $bytes = 0;
        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if ($file->isFile()) {
                    $bytes += (int) $file->getSize();
                    // A directory large enough that measuring it is itself slow
                    // is already past the ceiling; stop counting and say so.
                    if ($bytes > self::MAX_PLUGIN_BYTES) {
                        break;
                    }
                }
            }
        } catch (\Exception $e) {
            return 0;
        }
        return $bytes;
    }

    /**
     * Mint a download token for exactly these slugs.
     *
     * Stored hashed, like every other credential here: the transient holds no
     * usable token, so a database read does not become a read of the site's
     * plugin directory. One token per export, replacing any earlier one — an
     * export is the act that authorises the downloads, so the previous
     * export's authority ending with it is the correct behaviour and not a
     * limitation.
     */
    private static function mintDownloadToken(array $slugs): string {
        $token = wp_generate_password(48, false, false);
        set_transient(
            'wpos_transfer_dl_' . hash('sha256', $token),
            ['slugs' => array_values(array_unique($slugs)), 'issued' => time()],
            self::DOWNLOAD_TOKEN_TTL
        );
        return $token;
    }

    /**
     * Which credential this download request arrived with, or a WP_Error.
     *
     * THE BACKEND IS A CALLER HERE, and it arrives with the MCP key rather than
     * a download token. It has to: the destination and the source frequently
     * cannot reach each other at all (a sandbox container resolves the source's
     * localhost:PORT to itself), so the backend relays these files the same way
     * it already relays the content export — it is the one party that holds a
     * credential for both sides. The MCP key is strictly the stronger of the
     * two; a holder of it can call the export and mint itself a token anyway,
     * so accepting it directly adds no authority.
     *
     * @return array{slugs:?array}|\WP_Error `slugs` null means "vouched for by
     *         the MCP key, scoped to no particular export".
     */
    private static function downloadGrant(\WP_REST_Request $request) {
        if (self::authorizeMcpKey($request) === true) {
            return ['slugs' => null];
        }

        $token = (string) $request->get_param('token');
        $grant = $token === '' ? false : get_transient('wpos_transfer_dl_' . hash('sha256', $token));
        if (!is_array($grant) || empty($grant['slugs'])) {
            return new \WP_Error(
                'wpos_transfer_token_invalid',
                __('This download link has expired. Run the migration again.', 'ai-agent-for-wpos'),
                ['status' => 403]
            );
        }
        return $grant;
    }

    /**
     * Serve one plugin directory as a zip, to the holder of a download token.
     *
     * Streamed rather than returned through the REST response: a WP_REST_Response
     * carrying a 200 MB body is JSON-encoded, which means base64 and three
     * copies of the file in memory. The zip is built to a temp file, sent, and
     * deleted, so the peak cost is one copy on disk.
     */
    public static function downloadPlugin(\WP_REST_Request $request) {
        $slug  = (string) $request->get_param('slug');
        $grant = self::downloadGrant($request);
        if (is_wp_error($grant)) {
            return $grant;
        }

        /* The slug has to be one this token was minted for, compared as a whole
           string against a known list. That is what makes the path below safe:
           no traversal, no wildcard, nothing assembled from user input that was
           not already a directory name this site published a moment ago.
           A null list is the MCP-key caller, which named no export to be scoped
           to — so the slug is validated for shape instead, which is the same
           protection without the list. */
        if ($grant['slugs'] === null) {
            if (!self::slugIsSafe($slug)) {
                return new \WP_Error(
                    'wpos_transfer_slug_denied',
                    __('That is not a plugin directory name.', 'ai-agent-for-wpos'),
                    ['status' => 400]
                );
            }
        } elseif (!in_array($slug, (array) $grant['slugs'], true)) {
            return new \WP_Error(
                'wpos_transfer_slug_denied',
                __('That plugin was not part of this migration.', 'ai-agent-for-wpos'),
                ['status' => 403]
            );
        }

        $source = WP_PLUGIN_DIR . '/' . $slug;
        if (!file_exists($source)) {
            return new \WP_Error(
                'wpos_transfer_plugin_missing',
                __('That plugin is no longer installed on this site.', 'ai-agent-for-wpos'),
                ['status' => 404]
            );
        }

        $zip = Archive::directory($slug, $source);
        if (is_wp_error($zip)) {
            return $zip;
        }

        self::streamArchive($zip, $slug);
    }

    /**
     * Serve a theme directory, or a batch of media files, as a zip.
     *
     * The theme is a slug like a plugin. Media is a list of paths RELATIVE to
     * uploads, sent in the body because a hundred of them do not fit in a query
     * string — and validated against the resolved uploads directory in
     * Media::buildBatchZip, since every one of them arrived over the network.
     */
    public static function downloadAsset(\WP_REST_Request $request) {
        $grant = self::downloadGrant($request);
        if (is_wp_error($grant)) {
            return $grant;
        }

        $kind = (string) $request->get_param('kind');

        if ($kind === 'theme') {
            $slug = (string) $request->get_param('ref');
            if (!self::slugIsSafe($slug)) {
                return new \WP_Error(
                    'wpos_transfer_slug_denied',
                    __('That is not a theme directory name.', 'ai-agent-for-wpos'),
                    ['status' => 400]
                );
            }
            $zip = Themes::buildZip($slug);
            if (is_wp_error($zip)) {
                return $zip;
            }
            self::streamArchive($zip, $slug);
            return null;
        }

        if ($kind === 'media') {
            $files = $request->get_param('files');
            if (is_string($files)) {
                $decoded = json_decode($files, true);
                $files   = is_array($decoded) ? $decoded : explode('|', $files);
            }
            if (!is_array($files) || !$files) {
                return new \WP_Error(
                    'wpos_transfer_no_files_asked',
                    __('No media files were named.', 'ai-agent-for-wpos'),
                    ['status' => 400]
                );
            }
            $zip = Media::buildBatchZip($files);
            if (is_wp_error($zip)) {
                return $zip;
            }
            self::streamArchive($zip, 'media');
            return null;
        }

        return new \WP_Error(
            'wpos_transfer_unknown_asset',
            __('That is not something a transfer can download.', 'ai-agent-for-wpos'),
            ['status' => 400]
        );
    }

    /** A directory name and nothing else — no traversal, no path. */
    private static function slugIsSafe(string $slug): bool {
        return (bool) preg_match('/^[A-Za-z0-9._-]{1,128}$/', $slug) && strpos($slug, '..') === false;
    }

    /**
     * Send an archive and stop.
     *
     * Past this point WordPress must not add a byte to the body. The REST
     * server would otherwise print its JSON envelope after the archive and
     * produce a zip the destination cannot open.
     */
    private static function streamArchive(string $path, string $label): void {
        nocache_headers();
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . sanitize_file_name($label) . '.zip"');
        header('Content-Length: ' . (string) filesize($path));
        header('X-Robots-Tag: noindex, nofollow');
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        readfile($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streams the export file straight to the client; WP_Filesystem has no streaming read
        wp_delete_file($path);
        exit;
    }

    /**
     * Bring the source site here, straight after a site licence key has been
     * pasted.
     *
     * Runs on the destination, with the key that was just pasted as the
     * credential — the backend reads the source with the MCP key it holds for
     * it and hands the payload back.
     *
     * @param  string $migrationKey The site licence key that was pasted.
     * @return array{ran:bool, message:string, summary:array}
     */
    public static function pullFromSource(string $migrationKey): array {
        $fetched = self::fetchFromSource($migrationKey);
        if (empty($fetched['ok'])) {
            return ['ran' => false, 'message' => (string) $fetched['message'], 'summary' => []];
        }
        return self::applyPayload($migrationKey, (array) $fetched['payload']);
    }

    /**
     * Read the source site — and nothing else.
     *
     * Split from the import because of WHEN it has to happen: a MOVE relocates
     * the source row onto this URL, so by the time the licence has been applied
     * the backend resolves that key to a site sitting here, with this install's
     * own MCP key, and exports this site to itself. Called before the migrate
     * request, the row is still at its own address and the export is the source
     * it was meant to be. Harmless for a copy, which leaves the row where it is.
     *
     * @param  int $offset which page of posts to read; 0 also carries the
     *                     manifests that describe the whole site.
     * @return array{ok:bool, payload:?array, message:string}
     */
    public static function fetchFromSource(string $migrationKey, int $offset = 0): array {
        $apiUrl = Settings::getApiUrl();
        if ($apiUrl === '') {
            return ['ok' => false, 'payload' => null, 'message' => 'Backend API URL not configured.'];
        }

        $response = wp_remote_post(rtrim($apiUrl, '/') . '/api/license/transfer/export', [
            /* The source is reading a page of its content out; the backend
               allows itself 60s for that, so this has to outlast it rather than
               time out first and report a failure that did not happen. */
            'timeout'   => 90,
            'headers'   => ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            'body'      => wp_json_encode([
                'migrationKey' => $migrationKey,
                'offset'       => $offset,
                'limit'        => self::POSTS_PER_PAGE,
            ]),
            'sslverify' => true,
        ]);

        if (is_wp_error($response)) {
            return ['ok' => false, 'payload' => null, 'message' => $response->get_error_message()];
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (wp_remote_retrieve_response_code($response) !== 200 || empty($body['ok']) || empty($body['payload'])) {
            return [
                'ok'      => false,
                'payload' => null,
                'message' => (string) ($body['message'] ?? __('The source site’s pages could not be read.', 'ai-agent-for-wpos')),
            ];
        }

        return ['ok' => true, 'payload' => (array) $body['payload'], 'message' => ''];
    }

    /**
     * Put a fetched payload on this site, and tell the backend how the widget
     * ids were re-keyed.
     *
     * @return array{ran:bool, message:string, summary:array}
     */
    public static function applyPayload(string $migrationKey, array $payload): array {
        global $wpdb;

        $apiUrl = Settings::getApiUrl();

        /* NOTHING THIS RUN PRINTS MAY REACH THE RESPONSE.
         *
         * The import is the one place in the plugin that runs arbitrary other
         * people's code: it activates the source's plugins and theme, and their
         * activation hooks fire inside this request. On top of that, every
         * insert here can legitimately collide — a row the destination already
         * has — and on a site with WP_DEBUG on wpdb ECHOES each of those
         * collisions as `<div id="error">…</div>`.
         *
         * The response to this REST call is JSON, and the browser parses it. So
         * a single printed warning turned a transfer that had fully succeeded —
         * pages, terms, options, theme, plugins, all landed — into "Site
         * returned HTTP 200, not JSON — a security plugin or server error is
         * blocking the REST API." The user was told their firewall had blocked
         * a migration that was sitting finished underneath the message, and the
         * obvious next move, running it again, wipes the site to redo work that
         * was already done.
         *
         * So the whole import runs inside a buffer and with wpdb's printing
         * turned off, and whatever it produced is logged instead of served.
         * hide_errors(), not suppress_errors(): the first stops the echo and
         * keeps the error_log line, the second would take the record away too,
         * and that log is how a collision is ever diagnosed.
         *
         * Buffers are unwound to the level this opened at rather than by one
         * ob_get_clean(), so a plugin that closes more buffers than it opens
         * cannot leave this function eating the response of whatever wrapped
         * IT. */
        $obLevel      = ob_get_level();
        $showedErrors = $wpdb->hide_errors();
        $stray        = '';

        try {
            ob_start();
            $summary = self::importPayload($payload, true, $migrationKey);
        } finally {
            while (ob_get_level() > $obLevel) {
                $stray = ((string) ob_get_clean()) . $stray;
            }
            if ($showedErrors) {
                $wpdb->show_errors();
            }
        }

        if (trim($stray) !== '') {
            Security::logEvent('site_transfer_stray_output', [
                'bytes'   => strlen($stray),
                /* Enough to name the plugin or the query, not enough to put a
                   page of somebody's HTML in the security log. */
                'excerpt' => substr(trim(preg_replace('/\s+/', ' ', wp_strip_all_tags($stray))), 0, 300),
            ]);
        }

        /* Refused before anything was touched, and it has to read that way. The
           interlock returns a summary of zeroes, which on its own reports as a
           transfer that moved nothing rather than one that declined to run —
           and the difference is the whole point of refusing. The licence is
           applied either way by the caller, so the site is connected; only the
           content stayed where it was. */
        if (!empty($summary['aborted'])) {
            $reason = (string) ($summary['errors'][0] ?? __('The transfer was refused.', 'ai-agent-for-wpos'));
            Security::logEvent('site_content_transfer_refused', ['reason' => $summary['aborted']]);
            return ['ran' => false, 'message' => $reason, 'summary' => $summary];
        }

        /* WPOS's own widget rows name the WordPress widget ids of the site the
           work came from — the import just re-keyed every one of them. Telling
           the backend the mapping is what stops the first save of an imported
           widget from registering as brand new, spending a credit and taking a
           second slot against the plan for a widget the account already owns.
           Best-effort, like the transfer itself: the pages are already here. */
        if (!empty($summary['widget_map'])) {
            self::reportWidgetMap($apiUrl, $migrationKey, $summary['widget_map']);
        }

        Security::logEvent('site_content_transferred', [
            'posts'   => $summary['posts'],
            'updated' => $summary['updated'],
            'media'   => $summary['media'],
            'terms'   => $summary['terms'] ?? 0,
            'tables'  => $summary['tables'],
            'plugins' => $summary['plugins'] ?? [],
            'themes'  => $summary['themes'] ?? [],
            'options' => $summary['options'] ?? 0,
            'errors'  => count($summary['errors']),
        ]);

        return ['ran' => true, 'message' => '', 'summary' => $summary];
    }

    /**
     * Tell the backend what WordPress called the widgets it just imported.
     *
     * Same credential as the export — the key that was pasted — plus this
     * site's URL, which is how the backend knows which of the account's rows is
     * reporting (the copy's new row, or the moved one). Failure is logged and
     * swallowed: the content is already here, and a missed remap costs a credit
     * on some later save, never the transfer.
     *
     * @param array<int,int> $map source widget id → local widget id
     */
    private static function reportWidgetMap(string $apiUrl, string $migrationKey, array $map): void {
        $response = wp_remote_post(rtrim($apiUrl, '/') . '/api/license/transfer/widget-map', [
            'timeout'   => 15,
            'headers'   => ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            'body'      => wp_json_encode([
                'migrationKey' => $migrationKey,
                'siteUrl'      => home_url(),
                'map'          => (object) $map,
            ]),
            'sslverify' => true,
        ]);

        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            Security::logEvent('site_widget_remap_failed', [
                'widgets' => count($map),
                'error'   => is_wp_error($response)
                    ? $response->get_error_message()
                    : wp_remote_retrieve_response_code($response),
            ]);
        }
    }

    /**
     * Apply a payload produced by exportContent() to THIS site.
     *
     * Idempotent by SOURCE: every row it writes is stamped with the source post
     * or term it came from (Transfer\SourceRef), and a resumed run updates the
     * stamped row rather than guessing by slug and title — so a transfer that
     * is run twice converges on the same site the first run would have built,
     * instead of merging posts into each other or filling the site with copies.
     *
     * `widget_map` (source widget id → local widget id) is returned as well as
     * used internally: WPOS's own widget rows are keyed on the id WordPress
     * gave a widget, so the re-keying done here has to be reported back or
     * every one of those rows is left naming another install's widget.
     *
     * @return array{posts:int, updated:int, media:int, tables:array, errors:array, widget_map:array, aborted?:string}
     */
    public static function importPayload(array $payload, bool $replace = true, string $migrationKey = ''): array {
        global $wpdb;

        $result = [
            'posts' => 0, 'updated' => 0, 'media' => 0, 'removed' => 0, 'terms' => 0,
            'tables' => [], 'plugins' => [], 'themes' => [], 'options' => 0,
            'errors' => [], 'widget_map' => [],
            /* What did NOT arrive, as data rather than as prose: one entry per
               kind of gap ({what, missing, names}). Non-empty makes the run
               `partial` rather than `done` — see Transfer\Job::finish. */
            'incomplete' => [],
        ];
        $sourceUrl = isset($payload['site_url']) ? rtrim((string) $payload['site_url'], '/') : '';
        $destUrl   = rtrim(home_url(), '/');
        /* Defaulted, not required: a source running the older export sends no
           uploads_path, and the WordPress default is right for almost every
           install. Getting it wrong only costs the exemption, never the run. */
        $uploadsPath = (string) ($payload['uploads_path'] ?? '') ?: '/wp-content/uploads';

        /* Whether the FILES are coming too, which decides whether uploads URLs
           are rewritten to this domain. Both answers are correct in their own
           world and catastrophic in the other — see Transfer\Rewrite. */
        $mediaCrossed = !empty($payload['media']['files']);

        /* NOTHING IS DELETED UNTIL THE PAYLOAD IS KNOWN TO BE WHOLE.
         *
         * The export silently stopped at MAX_POSTS / MAX_ROWS_PER_TABLE and
         * reported what it had sent rather than what existed, so a source larger
         * than the ceiling produced a partial payload that looked complete. This
         * side then wiped itself to receive it. The result was a destination
         * emptied of its own content and refilled with part of somebody else's,
         * reported as a success — and neither half recoverable.
         *
         * `complete` comes from the source counting its own rows. Absent (an
         * older plugin that predates the field) it is treated as trustworthy,
         * because refusing every transfer from an un-upgraded source would break
         * the feature for the installs most likely to be migrating away from it;
         * an explicit `false` is refused outright.
         *
         * Refused BEFORE anything is cleared, which is the whole point: a
         * partial payload is survivable while the destination still has its own
         * content, and unrecoverable one line later. */
        if ($replace && isset($payload['complete']) && $payload['complete'] === false) {
            $lost = isset($payload['truncated']) && is_array($payload['truncated'])
                ? $payload['truncated'] : [];
            $result['aborted']  = 'incomplete_payload';
            $result['errors'][] = sprintf(
                /* translators: %s: a list like "posts 500 of 620". */
                __('Transfer stopped before any change: the source site is larger than one transfer can carry (%s). Nothing on this site was touched.', 'ai-agent-for-wpos'),
                self::describeTruncation($lost)
            );
            return $result;
        }

        /* A run that died between the delete and the end must not throw away
           what it had already landed. It used to skip the clear altogether on
           the retry — and with it the algorithm: the resumed run upserted on
           top, matching by slug and title, so its result depended on where the
           first one died. A clear cut short left the destination's own pages
           mixed in for good, and the guesses merged posts into each other.
           Now the retry runs the SAME steps as the first run, with one
           difference: the clear spares every row the earlier attempt stamped
           as this source's (Transfer\SourceRef), and the import updates those
           rows by their stamp. What survives is exactly what the first run
           would have produced. */
        $resumed = $replace && self::transferInterrupted() !== null;
        if ($resumed) {
            $result['resumed'] = true;
        }

        /* The clock, lifted here rather than inside the replace branch below.
           Installing plugins and a theme is the longest thing this does and it
           happens before any of that — a run that timed out during the
           downloads used to die before it had even reached the part it was
           protecting. */
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        @ignore_user_abort(true);

        /* The bar starts here, and only here: everything above this line can
           still refuse the run outright (an incomplete payload), and a bar that
           appeared and then vanished would say a transfer began when none did.
           Reset first, so a previous run's ending is never mistaken for this
           one's progress. */
        self::progressReset();
        self::progress('preparing', 0, 0);

        /* Where the files come from. Empty means this install has no backend
           configured, which the plugin pass reports for itself — the theme and
           the media pass are skipped rather than left to fail one HTTP request
           at a time against a URL with no host in it. */
        $relayBase = rtrim(Settings::getApiUrl(), '/');
        $assetRelay = $relayBase !== '' ? $relayBase . '/api/license/transfer/asset' : '';

        /* PLUGINS AND THE THEME FIRST, and the ordering is load-bearing four
         * times over.
         *
         * Elementor has to be ACTIVE before the posts land: its post types are
         * only registered when it is running, so the kit — every global colour
         * and font on the site — is neither cleared nor imported without it.
         * Its widgets have to be registered before their content is saved, or
         * the editor treats a page full of unknown widgets as damaged. The
         * destination's own pages have to be cleared against the same type list
         * the import is about to write. And the THEME has to be in place before
         * its `theme_mods` are written, because switch_theme() re-reads them.
         *
         * Non-fatal, like the media: what fails is named in `errors` and the
         * content still arrives. A page whose plugin is missing is a page that
         * can be fixed by installing the plugin; a page that never arrived is
         * not. */
        /* WHETHER THIS BUILD INSTALLS CODE AT ALL. The WordPress.org edition
           does not (feature `transfer_code_install`, and CodeInstaller is not
           in its zip); a full build on a site that forbids file changes must
           not either. Both lists the source's plugins and themes as
           `manual_install_required` instead, so the screen and the agent can
           name what to install by hand. The content still crosses. */
        $installCode = Edition::allows('transfer_code_install') && class_exists(CodeInstaller::class);
        if ($installCode && !wp_is_file_mod_allowed('wpos_transfer')) {
            $installCode = false;
            $result['errors'][] = __('Plugins and themes were not copied: this site does not allow WordPress to install or change code (DISALLOW_FILE_MODS or a file_mod_allowed filter).', 'ai-agent-for-wpos');
        }

        $result['plugins'] = $installCode
            ? CodeInstaller::importPlugins($payload, $migrationKey, $result)
            : ManualInstall::plugins($payload, $result);

        /* Counted, because a transfer now carries every theme the source had
           rather than the one it rendered — so this stage is a list to work
           through rather than a single step, and a bar that sat at one mark for
           all of it would look stalled. CodeInstaller::importThemes ticks per theme, which
           is also what keeps the job's heartbeat audible through the slowest
           part of the run (see Transfer\Job::state). */
        $themeCount = max(1, count((array) ($payload['themes']['items'] ?? [])));
        self::progress('theme', 0, $themeCount);
        if (!$installCode) {
            $result['themes'] = ManualInstall::themes($payload, $result);
        } else {
            $result['themes'] = $assetRelay === ''
                ? ['installed' => 0, 'activated' => '', 'skipped' => 0, 'failed' => [], 'active_installed' => false]
                : CodeInstaller::importThemes($payload, $assetRelay, $migrationKey, $result);
        }
        self::progress('theme', $themeCount, $themeCount);

        /* THE PLUGINS JUST ACTIVATED HAVE NOT BOOTED. Their code is loaded but
           their `init` ran before they existed, so the taxonomies and post
           types they register are not registered in this request — and every
           term in them used to be skipped on the first run and picked up only
           by a second one. Stood up here from the source's own description,
           before the clear (which only clears taxonomies that exist) and
           before the import. See Terms::ensureRegistered. */
        $result['registered'] = Terms::ensureRegistered($payload);

        /* A transfer REPLACES this site, it does not merge into it. Merging is
           what produced pages half from one site and half from another, and
           left the destination's own pages sitting among the arrivals with no
           way to tell which was which. The install is meant to become the site
           whose key was pasted, so what was here first goes.
           Still scoped to what a transfer can put back: posts, terms,
           attachment rows and this plugin's own tables. Users, comments and
           orders are untouched — deleting those would be deleting things this
           feature cannot bring back. */
        if ($replace) {
            /* Buy the time before spending it. A transfer cannot be made atomic
             * — wp_delete_post and a file download are not transactional and
             * there is nothing to roll back to — so the guard has to be that it
             * does not get interrupted, and that an interruption is visible.
             *
             * A breadcrumb that outlives the request: if this option is still
             * set on the next load, the transfer died between the delete and the
             * end — which is the one state the user must not have to infer from
             * an empty site. Cleared at the bottom on success. */
            update_option('wpos_transfer_in_progress', [
                'started'  => time(),
                'source'   => $sourceUrl,
                'expected' => (int) ($payload['pagination']['total'] ?? count($payload['posts'] ?? [])),
            ], false);

            self::progress('clearing', 0, 1);
            /* On a resumed run, what the earlier attempt already wrote from
               THIS source stays — see the note on $resumed above. */
            $keepPosts = $resumed && $sourceUrl !== '' ? array_values(self::stampedPosts($sourceUrl)) : [];
            $keepTerms = $resumed && $sourceUrl !== '' ? array_values(Terms::stampedTerms($sourceUrl)) : [];
            $result['removed'] = self::clearExistingContent(self::typesInPlay($payload), $keepPosts);
            $result['removed'] += Terms::clear($payload, $keepTerms);
            self::progress('clearing', 1, 1);
        }

        /* Ids are what everything points AT, and every row is re-keyed by the
           destination on insert, so each import records old id → new id and the
           next step rewrites through it. Without this the pages arrive
           referencing widget ids, term ids and attachment ids that belong to
           another install — which is exactly the "Widget not found", the empty
           header and the broken image a transferred site used to render. */
        /* The one stage with a real denominator, and the reason the bar can say
           "142 of 380" instead of a percentage nobody can check: the source
           counted its own posts before sending any of them (see exportContent),
           so this is the total the run is actually working through rather than
           the size of the page in hand. */
        self::progress('content', 0, (int) ($payload['pagination']['total'] ?? count((array) ($payload['posts'] ?? []))));

        $themeMap  = self::importTable($payload, 'themes', [], $result);
        $widgetMap = self::importTable($payload, 'widgets', ['theme_id' => $themeMap], $result);
        $result['widget_map'] = $widgetMap;
        self::importTable($payload, 'snippets', [], $result);
        self::importTable($payload, 'components', [], $result);

        /* Snippets that landed here still unreadable, named.
         *
         * The rows above were re-encrypted under this install's key on the way
         * in, so this should be empty — it is not empty when the SOURCE could
         * not decrypt its own row either (its salts changed at some point, and
         * the snippet was already dead over there), or when the source is
         * running a plugin old enough not to decrypt on the way out.
         *
         * Reported because the alternative is what this whole change exists to
         * end: a snippet that is listed, shown as active, and does nothing —
         * which on a WPOS-built site is an admin menu or a page header that
         * simply is not there, with no message anywhere saying why. */
        $deadSnippets = Migration\Snippets::unreadable();
        if ($deadSnippets) {
            /* The clone engine's sentence, not a second copy of it. One
               condition should not be two entries in the translation file. */
            $result['errors'][] = Migration\CloneJob::snippetsLostMessage($deadSnippets);
        }

        /* Terms before posts, because a post is filed into terms as it is
           created and a term id from the source means nothing here. */
        $termMap = Terms::import($payload, $result, $sourceUrl);
        $result['terms'] = count($termMap);

        $context = [
            'source_url'    => $sourceUrl,
            'dest_url'      => $destUrl,
            'uploads_path'  => $uploadsPath,
            'media_crossed' => $mediaCrossed,
            'widget_map'    => $widgetMap,
            'term_map'      => $termMap,
            /* What an earlier run of this same migration already wrote, by
               source id — matched FIRST, so a resumed run lands on the same
               rows the first one did instead of guessing by slug and title.
               See Transfer\SourceRef. */
            'stamped'       => $sourceUrl !== '' ? self::stampedPosts($sourceUrl) : [],
        ];

        /* Page one's posts, then every further page fetched straight from the
           source. Paging is what lets a real site cross at all: the payload is
           relayed as one JSON body, and a site with a builder keeps whole page
           layouts in post meta, so "all of it at once" is tens of megabytes
           through three hops and a timeout on the slowest of them. */
        $idMap   = [];
        $parents = [];
        $imported = [];
        self::importPosts((array) ($payload['posts'] ?? []), $context, $idMap, $parents, $imported, $result);

        $offset = (int) ($payload['pagination']['offset'] ?? 0) + count((array) ($payload['posts'] ?? []));
        $more   = !empty($payload['pagination']['has_more']);
        /* Where the paging ends, from the source's own count — so a page that
           cannot be read can be stepped over rather than ending the run. */
        $end        = min((int) ($payload['pagination']['total'] ?? 0), self::MAX_POSTS);
        $pageSize   = max(1, (int) ($payload['pagination']['limit'] ?? self::POSTS_PER_PAGE));
        $missed     = 0;
        $lostPages  = 0;
        $lastReason = '';
        while ($more && $migrationKey !== '') {
            /* RETRIED, THEN STEPPED OVER — never silently the end of the run.
               One failed page used to `break` here with a line in `errors`,
               and every page after it was never even asked for; the job then
               finished as `done`. A relay hiccup of a few seconds cost the
               back half of the site. Now each page gets the retries in
               Triage::retryDelays, a page that still will not come is counted
               as missing and skipped, and two in a row is the source being
               gone rather than flaky. Whatever is missing makes the run
               `partial` (see Transfer\Job::finish), not `done`. */
            $next = self::fetchFromSource($migrationKey, $offset);
            foreach (self::retryDelays() as $delay) {
                if (!empty($next['ok'])) {
                    break;
                }
                sleep($delay);
                $next = self::fetchFromSource($migrationKey, $offset);
            }

            if (empty($next['ok'])) {
                $lastReason = (string) $next['message'];
                $step       = $end > $offset ? min($pageSize, $end - $offset) : $pageSize;
                $missed    += $step;
                $offset    += $step;
                $lostPages++;
                if ($lostPages >= 2 || $end <= $offset) {
                    $missed += max(0, $end - $offset);
                    break;
                }
                continue;
            }
            $lostPages = 0;

            $page = (array) $next['payload'];
            $rows = (array) ($page['posts'] ?? []);
            if (!$rows) {
                break;
            }
            self::importPosts($rows, $context, $idMap, $parents, $imported, $result);
            $offset += count($rows);
            $more    = !empty($page['pagination']['has_more']);
        }

        if ($missed > 0) {
            $result['errors'][] = sprintf(
                /* translators: 1: number of posts, 2: the reason the source gave. */
                __('%1$d of the source site’s pages and posts could not be read, even after retrying (%2$s), so they did not arrive. Run the migration again to fetch them.', 'ai-agent-for-wpos'),
                $missed,
                $lastReason !== '' ? $lastReason : __('no reason given', 'ai-agent-for-wpos')
            );
            $result['incomplete'][] = ['what' => 'posts', 'missing' => $missed, 'names' => []];
        }

        /* THE MAP HAS TO BE WHOLE BEFORE ANYTHING IS RE-POINTED THROUGH IT.
           On a resumed run a post the first attempt wrote, whose page this
           attempt could not read, is still here and still referred to — by a
           menu item, a template condition, the front-page setting. Its stamp
           says which source post it is, so it goes into the map rather than
           every reference to it being dropped as "did not cross". */
        foreach ((array) $context['stamped'] as $sourceId => $localId) {
            if (!isset($idMap[(int) $sourceId]) && get_post((int) $localId)) {
                $idMap[(int) $sourceId] = (int) $localId;
            }
        }

        /* Hierarchy, now that every id is known. A child can arrive before its
           parent — and on a paged import, several pages before it — so a source
           parent id left unmapped would point at whatever post happens to hold
           that number locally. */
        foreach ($parents as $localId => $sourceParent) {
            if (isset($idMap[$sourceParent])) {
                wp_update_post(['ID' => (int) $localId, 'post_parent' => (int) $idMap[$sourceParent]]);
            }
        }

        /* And the ids buried in meta: the featured image, what each menu item
           points at, the gallery lists. Done here rather than at insert time
           for the same reason as the parents — an attachment or a menu target
           can be on a later page than the post that refers to it. */
        self::remapMetaIds($imported, $idMap, $termMap, $result);

        /* Templates last of the plugin's own tables, and only now: a template
           can be pinned to a page (`page_id`), and until the posts above
           existed there was no local id to pin it to. */
        self::importTable($payload, 'templates', ['page_id' => $idMap], $result);

        /* Site-wide settings, after the posts and the terms for the same reason
           as the templates: the front page, the Elementor kit and every menu
           location name a row that had to exist first. */
        self::progress('settings', 0, 1);
        $result['options'] = Options::import(
            $payload,
            $idMap,
            $termMap,
            $sourceUrl,
            $destUrl,
            $uploadsPath,
            $mediaCrossed,
            $result
        );

        /* The media FILES, last of all, because they are the only part that can
           finish after the request without anything being wrong meanwhile: the
           rows are in place, so the site is complete and navigable, and what is
           still arriving is pixels. Anything past the budget goes to cron. */
        self::progress('settings', 1, 1);

        if ($mediaCrossed && $assetRelay !== '') {
            /* Counted in FILES, not in attachments: a single image is an
               original plus half a dozen generated sizes, so an attachment
               count would have the bar finish while most of the downloading was
               still to come. Media::drain ticks per batch. */
            self::progress('media', 0, count((array) ($payload['media']['files'] ?? [])));
            $media = Media::pull($payload, $assetRelay, $migrationKey, $result);
            $result['media'] += (int) $media['files'];
            $result['media_queued'] = (int) $media['queued'];
        }

        self::progress('finishing', 0, 1);

        /* What turns a complete import into a working site. Everything above
           put rows in the database; this is the part that makes WordPress, the
           theme and Elementor believe them. */
        self::rebuildSite($result, array_values($idMap));

        /* Reached the end, so the breadcrumb goes. Anything that finds this
           option still set is looking at a run that died between the delete and
           here — see transferInterrupted(). */
        delete_option('wpos_transfer_in_progress');

        /* Left at 100 rather than deleted. The screen's last poll almost always
           lands after this line and before its own POST resolves, and a bar
           that reads "no progress" at that moment snaps back to indeterminate
           one frame before it is replaced by the summary. */
        self::progressFinish();

        return $result;
    }

    /**
     * Create or update one page of posts.
     *
     * @param array          $context    source/dest urls and the maps built so far.
     * @param array<int,int> $idMap      accumulated source id → local id.
     * @param array<int,int> $parents    accumulated local id → source parent id.
     * @param array<int,int> $imported   accumulated local ids, for the meta remap pass.
     */
    private static function importPosts(array $posts, array $context, array &$idMap, array &$parents, array &$imported, array &$result): void {
        $sourceUrl    = (string) $context['source_url'];
        $destUrl      = (string) $context['dest_url'];
        $uploadsPath  = (string) $context['uploads_path'];
        $mediaCrossed = (bool) $context['media_crossed'];
        $widgetMap    = (array) $context['widget_map'];
        $termMap      = (array) $context['term_map'];

        /* Only reached when the source is too old to send a media manifest, in
           which case featured images are fetched one at a time over HTTP —
           bounded by wall clock, because that is the half most likely to hang. */
        $mediaDeadline = microtime(true) + self::MEDIA_BUDGET_SECONDS;
        $mediaSkipped  = 0;

        foreach ($posts as $p) {
            /* ONE POST'S PLUGIN HOOK MAY NOT END THE MIGRATION.
               Everything in here fires other people's code: wp_insert_post
               runs every save_post and wp_after_insert_post handler on the
               site, add_post_meta runs their meta hooks, and all of it runs
               against a half-built site whose ids mean something new.
               Elementor throws a plain `\Exception('Invalid post.')` from
               its page-settings manager when it is asked about a post that
               is not there yet — and uncaught, that came out of here, past
               the whole rest of the import, and reached Transfer\Job's
               catch-all as "The migration stopped with an error: Invalid
               post." Every post after it, the menus, the widgets and the
               finalise steps never ran, and the user was shown a naked
               WordPress phrase over a site that was genuinely half-copied.
               wp_insert_post's own failures are already WP_Errors that cost
               one post (see is_wp_error below); a THROW from the same call
               cost the migration. It costs one post now too.
               Finalise::rebuild takes the identical exception the identical
               way, and for the same reason. */
            try {
                /* One post, one tick. Rate-limited inside progressTick, so a site
                   with four thousand posts costs the same number of option writes
                   as one with forty — a write a second, whatever the shape of the
                   site going through here. */
                self::progressTick();

                $type     = (string) ($p['type'] ?? 'page');
                $slug     = sanitize_title((string) ($p['name'] ?? ''));
                $sourceId = (int) ($p['source_id'] ?? 0);

                /* Which local post this one IS, if any — see findExisting and
                   Transfer\SourceRef for why this is no longer "the first post
                   with that slug, else the newest post with that title". */
                $existing = self::findExisting(
                    $type,
                    $slug,
                    (string) ($p['title'] ?? ''),
                    $sourceId,
                    (array) ($context['stamped'] ?? []),
                    $idMap
                );

                $content = (string) ($p['content'] ?? '');
                // Links between the transferred pages have to point at THIS site,
                // or every internal link walks the visitor back to the site the
                // content came from.
                $content = Rewrite::urls($content, $sourceUrl, $destUrl, $uploadsPath, $mediaCrossed);
                // The block that renders an agent-built page carries the widget's
                // row id: `<!-- wp:wpos/name {"_ewbWidgetId":2476} -->` (older content: the pre-rename block namespace).
                // GutenbergRegistry::renderBlock looks that id up and prints
                // "Widget not found." when it belongs to another install.
                $content = self::remapWidgetIds($content, $widgetMap);

                $postArr = [
                    'post_type'      => $type,
                    'post_status'    => (string) ($p['status'] ?? 'draft'),
                    'post_title'     => (string) ($p['title'] ?? ''),
                    'post_name'      => $slug,
                    'post_content'   => $content,
                    'post_excerpt'   => (string) ($p['excerpt'] ?? ''),
                    'menu_order'     => (int) ($p['menu_order'] ?? 0),
                    'post_password'  => (string) ($p['password'] ?? ''),
                    'comment_status' => (string) ($p['comment_status'] ?? ''),
                    'ping_status'    => (string) ($p['ping_status'] ?? ''),
                    'post_mime_type' => (string) ($p['mime_type'] ?? ''),
                ];

                /* The date, which used to be dropped. Every post arrived stamped
                   with the moment of the migration, so a blog's archive collapsed
                   into one day, "recent posts" listed them in insert order and
                   anything scheduled lost its schedule. */
                if (!empty($p['date'])) {
                    $postArr['post_date'] = (string) $p['date'];
                }
                if (!empty($p['date_gmt']) && (string) $p['date_gmt'] !== '0000-00-00 00:00:00') {
                    $postArr['post_date_gmt'] = (string) $p['date_gmt'];
                }

                /* Authorship, matched to a local account by email. Users do not
                   cross — a user row is a credential — so the fallback is whoever
                   is running the import, which on a REST call is the site's own
                   admin. Without it every post is authored by user 1 regardless. */
                $author = self::resolveAuthor((string) ($p['author'] ?? ''));
                if ($author) {
                    $postArr['post_author'] = $author;
                }

                if ($existing) {
                    $postArr['ID'] = $existing->ID;
                }

                $newId = wp_insert_post(wp_slash($postArr), true);
                if (is_wp_error($newId)) {
                    $result['errors'][] = sprintf('%s: %s', $postArr['post_title'], $newId->get_error_message());
                    continue;
                }

                $idMap[$sourceId] = (int) $newId;
                $imported[] = (int) $newId;
                $existing ? $result['updated']++ : $result['posts']++;

                $sourceParent = (int) ($p['parent'] ?? 0);
                if ($sourceParent) {
                    $parents[(int) $newId] = $sourceParent;
                }

                foreach (($p['meta'] ?? []) as $key => $values) {
                    // An older source sends its own stamp; this install writes its own below.
                    if ((string) $key === SourceRef::META_KEY) {
                        continue;
                    }
                    delete_post_meta($newId, $key);
                    foreach ((array) $values as $v) {
                        // Builder payloads keep widget ids in meta as well as in
                        // the block comment, so the same remap has to reach here.
                        if (is_string($v)) {
                            $v = self::remapWidgetIds($v, $widgetMap);
                        }
                        /* And the URL rewrite has to reach here too, which it did
                           not. `_elementor_data` is the entire page — every image
                           src, every link, every background — held as JSON in post
                           meta, so a rewrite that only touched post_content left an
                           Elementor page pointing at the source for all of it. The
                           moment the source went away, so did the design. */
                        $v = Rewrite::urls($v, $sourceUrl, $destUrl, $uploadsPath, $mediaCrossed);
                        // Documented exception to spec 03 §4.4 rule 1: site-transfer import restores whole-site meta (incl. _elementor_data) in bulk; see spec 09 §3.
                        add_post_meta($newId, $key, wp_slash($v));
                    }
                }

                if (!empty($p['template'])) {
                    update_post_meta($newId, '_wp_page_template', (string) $p['template']);
                }

                /* Where it came from, so the next run of this migration finds
                   THIS row by that and nothing else. */
                if ($sourceId && $sourceUrl !== '') {
                    update_post_meta((int) $newId, SourceRef::META_KEY, SourceRef::ref($sourceUrl, $sourceId));
                }

                /* An attachment's guid is what a handful of plugins and every RSS
                   reader use to name the file. WordPress generates one on insert
                   pointing at this site's uploads, which is right — but a source
                   whose uploads live somewhere unusual needs the rewritten original
                   instead, and wp_insert_post has no parameter for it. */
                if ($type === 'attachment' && !empty($p['guid'])) {
                    self::setGuid((int) $newId, Rewrite::urls((string) $p['guid'], $sourceUrl, $destUrl, $uploadsPath, true));
                }

                Terms::assign((int) $newId, (array) ($p['terms'] ?? []), $termMap);

                /* The old one-at-a-time featured image fetch, kept only for a
                   source with no media manifest. When the library crosses as files,
                   `_thumbnail_id` is re-pointed in the meta pass instead — which is
                   one map lookup rather than an HTTP request per image. */
                if (!$mediaCrossed && !empty($p['featured_image'])) {
                    if (microtime(true) >= $mediaDeadline) {
                        $mediaSkipped++;
                    } else {
                        $attachId = self::sideloadImage((string) $p['featured_image'], (int) $newId);
                        if ($attachId) {
                            set_post_thumbnail($newId, $attachId);
                            $result['media']++;
                        }
                    }
                }
            } catch (\Throwable $e) {
                /* Named by the post, because the message alone ("Invalid
                   post.") says nothing about which page to go and look at. */
                $result['errors'][] = sprintf(
                    /* translators: 1: the post title, 2: the error reported. */
                    __('A plugin raised an error while importing "%1$s": %2$s. The rest of the migration continued.', 'ai-agent-for-wpos'),
                    (string) ($p['title'] ?? '') !== '' ? (string) $p['title'] : (string) ($p['name'] ?? ''),
                    rtrim($e->getMessage(), '.')
                );
            }
        }

        if ($mediaSkipped > 0) {
            /* Said out loud rather than left as a lower number in `media`. The
               pages are all here and correct; re-running the transfer picks the
               images up, because the import matches by slug and updates. */
            $result['errors'][] = sprintf(
                /* translators: %d: number of images not fetched. */
                _n(
                    '%d featured image was not copied — the source took too long. The pages are all here; run the transfer again to pick it up.',
                    '%d featured images were not copied — the source took too long. The pages are all here; run the transfer again to pick them up.',
                    $mediaSkipped,
                    'ai-agent-for-wpos'
                ),
                $mediaSkipped
            );
        }
    }

    /**
     * The local post an arriving one should UPDATE, or null to create it.
     *
     * In the order SourceRef::matchStrategies gives, and every step is exact:
     *
     *   source  the stamp an earlier run of this migration left on the row.
     *   slug    post_name AND post_type, by query — not get_page_by_path(),
     *           which searches attachments alongside whatever type it is asked
     *           for and let a page overwrite the image with its slug.
     *   title   post_title AND post_type, only for a post with no slug, and
     *           never for an empty title: WP_Query drops `title => ''` as an
     *           unset argument and answered with the NEWEST post of the type,
     *           so every untitled post in a run was written over the same row.
     *
     * A row already claimed — by this run, or stamped as a DIFFERENT source
     * post from the same source — is never a slug or title match. Two source
     * pages called `about` under different parents are two pages.
     *
     * @param array<int,int> $stamped source id → local id, from earlier runs.
     * @param array<int,int> $idMap   source id → local id, this run so far.
     */
    private static function findExisting(string $type, string $slug, string $title, int $sourceId, array $stamped, array $idMap): ?\WP_Post {
        global $wpdb;

        $claimed = array_flip(array_map('intval', array_values($idMap)));
        $owned   = array_flip(array_map('intval', array_values($stamped)));

        foreach (SourceRef::matchStrategies($type, $slug, $title) as $strategy) {
            if ($strategy === 'source') {
                if ($sourceId && isset($stamped[$sourceId])) {
                    $post = get_post((int) $stamped[$sourceId]);
                    if ($post instanceof \WP_Post && $post->post_type === $type) {
                        return $post;
                    }
                }
                continue;
            }

            $column = $strategy === 'slug' ? 'post_name' : 'post_title';
            $value  = $strategy === 'slug' ? $slug : $title;
            $ids    = $wpdb->get_col($wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts}
                  WHERE %i = %s AND post_type = %s
                    AND post_status NOT IN ('trash', 'auto-draft', 'inherit')
                  ORDER BY ID ASC LIMIT 25",
                $column,
                $value,
                $type
            ));
            foreach ((array) $ids as $id) {
                $id = (int) $id;
                if (isset($claimed[$id]) || isset($owned[$id])) {
                    continue;
                }
                $post = get_post($id);
                if ($post instanceof \WP_Post) {
                    return $post;
                }
            }
        }

        return null;
    }

    /**
     * Posts an earlier run imported from this source: source id → local id.
     * One query, read once per run.
     *
     * @return array<int,int>
     */
    private static function stampedPosts(string $sourceUrl): array {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s",
            SourceRef::META_KEY,
            '%@' . SourceRef::siteHash($sourceUrl)
        ), ARRAY_A);

        $out = [];
        foreach ((array) $rows as $row) {
            $sourceId = SourceRef::sourceIdFor((string) $row['meta_value'], $sourceUrl);
            if ($sourceId) {
                $out[$sourceId] = (int) $row['post_id'];
            }
        }
        return $out;
    }

    /**
     * The local user id for an author, or 0.
     *
     * Cached per run: a blog with 400 posts by one author would otherwise ask
     * the users table 400 times for the same answer.
     */
    private static function resolveAuthor(string $email): int {
        static $cache = [];

        if ($email === '') {
            return 0;
        }
        if (array_key_exists($email, $cache)) {
            return $cache[$email];
        }

        $user = get_user_by('email', $email);
        return $cache[$email] = $user ? (int) $user->ID : 0;
    }

    /** Set a post's guid, which wp_insert_post does not accept as a field. */
    private static function setGuid(int $postId, string $guid): void {
        global $wpdb;

        if ($guid === '') {
            return;
        }
        $wpdb->update($wpdb->posts, ['guid' => $guid], ['ID' => $postId]);
        clean_post_cache($postId);
    }

    /**
     * Re-point the ids that live inside post meta.
     *
     * The commonest silent breakage in a migration, and the reason a site can
     * arrive complete and still look wrong: a featured image that names
     * attachment 4213, a menu item that names page 88, a gallery that lists
     * twelve ids. Every one of those numbers belongs to the source, and on this
     * install it is either nothing or somebody else's row.
     *
     * Menu items are the fiddly case. `_menu_item_object_id` is a POST id when
     * the item points at a page and a TERM id when it points at a category, and
     * the only way to tell is `_menu_item_type` on the same post — so it is
     * read first and the right map is used. Getting that wrong puts a menu
     * entry on a page that has nothing to do with it, which reads as the
     * migration having scrambled the site.
     *
     * @param array<int,int> $imported local post ids from this run.
     */
    private static function remapMetaIds(array $imported, array $idMap, array $termMap, array &$result): void {
        if (!$imported || (!$idMap && !$termMap)) {
            return;
        }

        $simpleKeys = Inventory::postIdMeta();

        foreach (array_chunk($imported, 200) as $chunk) {
            foreach ($chunk as $postId) {
                $postId = (int) $postId;

                foreach ($simpleKeys as $key) {
                    /* Both menu-item keys are handled after this loop — one
                       because the map to use depends on `_menu_item_type`, the
                       other because it names a menu item that may not have been
                       imported yet. Remapping either here as well would apply
                       the map twice, and a map applied twice follows a chain
                       (10 → 50, then 50 → 70) into an id nothing asked for. */
                    if ($key === '_menu_item_object_id' || $key === '_menu_item_menu_item_parent') {
                        continue;
                    }
                    $value = get_post_meta($postId, $key, true);
                    if ($value === '' || $value === null) {
                        continue;
                    }
                    if ($key === '_product_image_gallery') {
                        // A comma-separated list of attachment ids.
                        $ids = array_filter(array_map('intval', explode(',', (string) $value)));
                        $mapped = [];
                        foreach ($ids as $id) {
                            if (isset($idMap[$id])) {
                                $mapped[] = (int) $idMap[$id];
                            }
                        }
                        update_post_meta($postId, $key, implode(',', $mapped));
                        continue;
                    }
                    $id = (int) $value;
                    if ($id && isset($idMap[$id])) {
                        update_post_meta($postId, $key, (int) $idMap[$id]);
                    } elseif ($id && $key === '_thumbnail_id') {
                        /* Names an attachment that did not cross. Removed
                           rather than left: a thumbnail id pointing at an
                           unrelated local post renders somebody else's picture
                           at the top of the page, which is worse than none. */
                        delete_post_meta($postId, $key);
                    }
                }

                $menuType = (string) get_post_meta($postId, '_menu_item_type', true);
                if ($menuType === '') {
                    continue;
                }
                $object = (int) get_post_meta($postId, '_menu_item_object_id', true);
                if ($object) {
                    $map = $menuType === 'taxonomy' ? $termMap : $idMap;
                    if (isset($map[$object])) {
                        update_post_meta($postId, '_menu_item_object_id', (int) $map[$object]);
                    }
                }
            }
        }

        /* Menu item parents are POST ids of other menu items, and a sub-item
           can be imported before the item it hangs off. Done after the loop for
           that reason. */
        foreach ($imported as $postId) {
            $parent = (int) get_post_meta((int) $postId, '_menu_item_menu_item_parent', true);
            if ($parent && isset($idMap[$parent])) {
                update_post_meta((int) $postId, '_menu_item_menu_item_parent', (int) $idMap[$parent]);
            }
        }

        /* And the ids inside VALUES — builder JSON, template conditions,
           display rules, block markup. Same second pass, same reason: the
           template a page embeds or the menu a block names can arrive pages
           after the page itself. */
        foreach ($imported as $postId) {
            try {
                self::remapEmbeddedIds((int) $postId, $idMap, $termMap);
            } catch (\Throwable $e) {
                // One post's odd data costs that post's references, not the run.
                $result['errors'][] = sprintf(
                    /* translators: 1: post id, 2: the error reported. */
                    __('The references inside post %1$d could not be updated: %2$s.', 'ai-agent-for-wpos'),
                    (int) $postId,
                    rtrim($e->getMessage(), '.')
                );
            }
        }
    }

    /**
     * Re-point the ids one post keeps inside its content and meta VALUES.
     *
     * Each is read, passed through Transfer\IdRemapper, and written back only
     * if it changed — so a post with nothing to re-point costs reads and no
     * writes, and nothing is re-saved into a subtly different encoding.
     */
    private static function remapEmbeddedIds(int $postId, array $idMap, array $termMap): void {
        global $wpdb;

        /* The page itself, as Elementor stores it: slashed JSON. Template
           widgets, global widgets, every image control, the nav menu widget.
           Documented exception to spec 03 §4.4 rule 1 (part of the bulk restore); see spec 09 §3. */
        $data = get_post_meta($postId, '_elementor_data', true);
        if (is_string($data) && $data !== '') {
            $mapped = IdRemapper::elementorJson($data, $idMap, $termMap);
            if ($mapped !== $data) {
                update_post_meta($postId, '_elementor_data', wp_slash($mapped));
            }
        } elseif (is_array($data) && $data) {
            $mapped = IdRemapper::elementorElements($data, $idMap, $termMap);
            if ($mapped !== $data) {
                update_post_meta($postId, '_elementor_data', wp_slash(wp_json_encode($mapped)));
            }
        }

        // Document settings — on the kit, the site logo and favicon.
        $settings = get_post_meta($postId, '_elementor_page_settings', true);
        if (is_array($settings) && $settings) {
            $mapped = IdRemapper::elementorSettings($settings, $idMap, $termMap);
            if ($mapped !== $settings) {
                update_post_meta($postId, '_elementor_page_settings', wp_slash($mapped));
            }
        }

        // A theme-builder template's own conditions.
        $conditions = get_post_meta($postId, '_elementor_conditions', true);
        if (is_array($conditions) && $conditions) {
            $mapped = IdRemapper::conditionStrings($conditions, $idMap, $termMap);
            if ($mapped !== array_values($conditions)) {
                update_post_meta($postId, '_elementor_conditions', $mapped);
            }
        }

        // Header & Footer Builder and Astra custom layouts: where they show.
        foreach (IdRemapper::TARGET_RULE_META as $key) {
            $rules = get_post_meta($postId, $key, true);
            if (is_array($rules) && $rules) {
                $mapped = IdRemapper::targetRules($rules, $idMap, $termMap);
                if ($mapped !== $rules) {
                    update_post_meta($postId, $key, wp_slash($mapped));
                }
            }
        }

        /* Block markup: navigation refs, synced patterns, template parts,
           image ids. Written with a direct update rather than wp_update_post,
           which would run kses over a template's markup, cut a revision and
           fire every save_post handler on the site a second time for a change
           of digits. */
        $content = (string) get_post_field('post_content', $postId, 'raw');
        if ($content !== '' && (strpos($content, '<!-- wp:') !== false || strpos($content, 'wp-image-') !== false)) {
            $mapped = IdRemapper::blockContent($content, $idMap, $termMap);
            if ($mapped !== $content) {
                $wpdb->update($wpdb->posts, ['post_content' => $mapped], ['ID' => $postId]);
                clean_post_cache($postId);
            }
        }
    }

    /**
     * Make WordPress, the theme and Elementor believe what was just written to
     * the database.
     *
     * An import is rows; a working site is rows plus everything derived from
     * them, and none of the derived things know an import happened. Left alone
     * the destination serves 404s on pages that exist and stylesheets belonging
     * to pages that no longer do — a site that is complete and looks broken,
     * which is the exact failure "it doesn't work after migrating" describes.
     *
     *   Rewrite rules   are cached against the slugs that existed when they were
     *                   flushed. Every arriving page is a new slug, and the
     *                   permalink STRUCTURE itself has just been replaced by the
     *                   source's.
     *   Elementor CSS   is compiled per post into files under uploads and
     *                   pointed at by `_elementor_css` meta. Those files were
     *                   built from the DESTINATION's old content. Cleared,
     *                   Elementor recompiles each page on its first view.
     *   Menu locations  are a theme mod that was just written; the theme reads
     *                   them from cache.
     */
    private static function rebuildSite(array &$result, array $importedIds = []): void {
        /* Compiled CSS describing another install's files, the builder flag the
           front end reads, and this plugin's own caches — all three of them,
           from the same place the whole-site clone calls, so the two paths
           cannot disagree about what a migration has to repair.
           SCOPED TO WHAT THIS IMPORT WROTE. A transfer lands some pages on a
           site that already has its own, and a builder-flag repair that ranged
           over the whole database would be an operation on posts nobody asked
           it to touch. The clone passes nothing, because there every post came
           from the same place. */
        /* EVERY CALL HERE RUNS SOMEBODY ELSE'S CODE, AND ONE OF THEM THROWING
           MUST NOT UNDO A MIGRATION THAT HAS ALREADY LANDED.
           This is the last thing the import does. The posts are written, the
           media is here, the widgets are re-keyed — the migration HAPPENED.
           What is left is telling WordPress and its plugins to look again, and
           `flush_rewrite_rules` alone runs every `init` and
           `registered_post_type` handler on the site, against a database whose
           post ids all changed a moment ago.

           Elementor throws a plain `\Exception('Invalid post.')` from its
           page-settings manager when it is asked about a post that is no longer
           there — and uncaught, that came out of here, past the `delete_option`
           that clears the interrupted-transfer breadcrumb, and reached
           Transfer\Job's catch-all as "The migration stopped with an error:
           Invalid post." The user was shown a failure, and a naked WordPress
           phrase as the reason, over a site that had in fact been migrated —
           and the breadcrumb left behind then made the NEXT page load announce
           an interrupted transfer too.

           So each step is taken separately and a throw becomes a line in the
           report. Finalise::rebuild — the whole-site clone's version of this
           function — has taken the identical exception the identical way since
           it was written; this path simply never got the same treatment, which
           is why the same migration failed on the engine the trial sandboxes
           use and succeeded on the other one. */
        $steps = [
            'repairing the page builders' => static function () use (&$result, $importedIds): void {
                /* SCOPED TO WHAT THIS IMPORT WROTE. A transfer lands some pages
                   on a site that already has its own, and a builder-flag repair
                   that ranged over the whole database would be an operation on
                   posts nobody asked it to touch. The clone passes nothing,
                   because there every post came from the same place. */
                $builders = PostMigrationRepair::run($importedIds);
                foreach ($builders['errors'] as $error) {
                    $result['errors'][] = $error;
                }
            },
            /* Elementor Pro keeps WHICH template applies WHERE in one option,
               derived from each template's `_elementor_conditions`. Both were
               re-pointed above; asking Pro to derive the option afresh from
               the meta is its own answer to "is this consistent", and the one
               it trusts. Only when Pro was running before this request began
               — activated moments ago, its document types are not registered
               yet, and a regenerate then would build an EMPTY option over the
               re-pointed one. The compiled CSS was cleared by the step above. */
            'rebuilding the theme builder conditions' => static function (): void {
                self::regenerateThemeBuilderConditions();
            },
            // Term counts are maintained incrementally and every post just moved.
            'recounting the categories and tags' => static function (): void {
                foreach (Inventory::taxonomies() as $tax) {
                    if (taxonomy_exists($tax)) {
                        $terms = get_terms(['taxonomy' => $tax, 'hide_empty' => false, 'fields' => 'ids']);
                        if (!is_wp_error($terms) && $terms) {
                            wp_update_term_count_now($terms, $tax);
                        }
                    }
                }
            },
            // Slugs and the permalink structure changed wholesale, so the
            // cached rules describe the old site.
            'rebuilding the permalink rules' => static function (): void {
                flush_rewrite_rules(false);
            },
            'clearing the object cache' => static function (): void {
                wp_cache_flush();
            },
        ];

        foreach ($steps as $what => $step) {
            try {
                $step();
            } catch (\Throwable $e) {
                $result['errors'][] = sprintf(
                    /* translators: 1: what was being done, 2: the error reported. */
                    __('A plugin raised an error while %1$s: %2$s. The migration itself completed.', 'ai-agent-for-wpos'),
                    $what,
                    // Elementor's reads "Invalid post." — its full stop plus
                    // this sentence's would print "Invalid post..".
                    rtrim($e->getMessage(), '.')
                );
            }
        }
    }

    /**
     * Ask Elementor Pro to rebuild its conditions cache, if it can.
     *
     * Every step guarded, because this is reaching into another plugin's
     * internals (Modules\ThemeBuilder → conditions manager → cache) whose shape
     * has changed between versions. And if the rebuild comes back empty where
     * the imported option had templates, the imported one is put back: an
     * empty cache is Pro not being ready, not the site having no header.
     */
    private static function regenerateThemeBuilderConditions(): void {
        if (!class_exists('\ElementorPro\Plugin') || !did_action('elementor_pro/init')) {
            return;
        }
        $pro     = \ElementorPro\Plugin::instance();
        $modules = $pro->modules_manager ?? null;
        $module  = ($modules && method_exists($modules, 'get_modules')) ? $modules->get_modules('theme-builder') : null;
        if (!$module || !method_exists($module, 'get_conditions_manager')) {
            return;
        }
        $manager = $module->get_conditions_manager();
        $cache   = ($manager && method_exists($manager, 'get_cache')) ? $manager->get_cache() : null;
        if (!$cache || !method_exists($cache, 'regenerate')) {
            return;
        }

        $before = get_option('elementor_pro_theme_builder_conditions');
        $cache->regenerate();
        wp_cache_delete('elementor_pro_theme_builder_conditions', 'options');
        $after = get_option('elementor_pro_theme_builder_conditions');

        if (empty($after) && !empty($before)) {
            update_option('elementor_pro_theme_builder_conditions', $before);
        }
    }

    /**
     * The record of a transfer that started clearing this site and never
     * finished, or null.
     *
     * Exists because the one thing a half-run transfer cannot do is explain
     * itself: the delete has happened, the import has not, and all the user sees
     * is a site with fewer pages than it had. Every other failure in here
     * returns something; this one used to return nothing at all, because the
     * process was gone.
     */
    public static function transferInterrupted(): ?array {
        $state = get_option('wpos_transfer_in_progress');
        return is_array($state) ? $state : null;
    }

    /**
     * "posts 500 of 620, widgets 1000 of 1400" — what the source could not send.
     *
     * Named rather than counted, because "the transfer was too big" leaves the
     * user with nothing to act on, while knowing it was the posts tells them
     * which site is the one that has to move another way.
     */
    private static function describeTruncation(array $truncated): string {
        $parts = [];
        foreach ($truncated as $what => $counts) {
            $parts[] = sprintf(
                '%s %d of %d',
                (string) $what,
                (int) ($counts['exported'] ?? 0),
                (int) ($counts['total'] ?? 0)
            );
        }
        return $parts ? implode(', ', $parts) : __('size unknown', 'ai-agent-for-wpos');
    }

    /**
     * Empty this site of what a transfer replaces, and report how much went.
     *
     * Deliberately narrow, still: posts of the types in play, their attachment
     * ROWS (the files stay — see Media::clearAttachments) and this plugin's own
     * tables. Users, comments and orders belong to people rather than to a
     * design, and this feature cannot put them back.
     */
    private static function clearExistingContent(array $types, array $keep = []): int {
        global $wpdb;

        $removed = 0;
        $keep    = array_flip(array_map('intval', $keep));

        /* Attachments first and separately, because they are the one type whose
           rows go while its files stay: the arriving library unpacks into the
           same uploads directory, and a file already there is one the transfer
           does not have to fetch again. */
        $types = array_values(array_diff($types, ['attachment']));
        $removed += Media::clearAttachments(array_keys($keep));

        /* The same list the import is about to write, which is what makes this
           a replacement rather than a merge. Hard-coded to page + post, it left
           the destination's own Elementor kit, menus and templates in place
           while the source's arrived beside them — two kits on one install, and
           Elementor picks whichever `elementor_active_kit` names, so the site
           rendered in a palette belonging to neither of them. */
        $ids = get_posts([
            'post_type'        => $types,
            'post_status'      => 'any',
            'numberposts'      => -1,
            'fields'           => 'ids',
            'suppress_filters' => false,
        ]);
        /* ELEMENTOR'S SITE SETTINGS KIT REFUSES TO BE DELETED — AND TAKES THE
           WHOLE REQUEST WITH IT.

           KitsManager::before_delete_kit() hooks 'before_delete_post' and,
           when the post is a kit, answers with wp_die() carrying an HTML
           confirmation dialog. In wp-admin that is a page asking "are you
           sure"; inside this REST request it is the END of the request. The
           migration stopped part-way through emptying the site — some pages
           gone, nothing imported — and the licence screen printed Elementor's
           raw markup as the reason, beginning "<h4> Are you sure you want to
           delete your Site Settings?</h4>".

           Elementor skips that dialog for its own revert with a PRIVATE flag,
           so the only opt-out it offers a caller outside that class is the one
           it reads off the query string. Set for the length of the wipe and put
           back after: a REST request's $_GET belongs to whatever dispatched
           it, not to us. */
        $hadForceDeleteKit  = array_key_exists('force_delete_kit', $_GET);
        $prevForceDeleteKit = $hadForceDeleteKit ? $_GET['force_delete_kit'] : null;
        $_GET['force_delete_kit'] = '1';

        try {
            foreach ($ids as $id) {
                // Landed by an earlier attempt at this same migration.
                if (isset($keep[(int) $id])) {
                    continue;
                }
                // force = true: a trashed page still holds the slug the incoming
                // one wants, and WordPress would hand the arrival a '-2' suffix.
                if (wp_delete_post((int) $id, true)) {
                    $removed++;
                }
            }
        } finally {
            if ($hadForceDeleteKit) {
                $_GET['force_delete_kit'] = $prevForceDeleteKit;
            } else {
                unset($_GET['force_delete_kit']);
            }
        }

        foreach (self::tableMap() as $table) {
            $name = $wpdb->prefix . $table;
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $name)) === $name) {
                $wpdb->query("DELETE FROM `{$name}`");
            }
        }

        return $removed;
    }

    /**
     * Insert one exported table, returning its old id → new id map.
     *
     * The destination re-keys every row, so anything that pointed at a row by
     * id — a block naming its widget, a widget naming its theme, a template
     * pinned to a page — has to be rewritten through these maps or it lands
     * pointing at whatever happens to hold that number here.
     *
     * @param array $refs column => map, applied to each row before insert.
     * @return array<int,int>
     */
    private static function importTable(array $payload, string $key, array $refs, array &$result): array {
        global $wpdb;

        $map  = [];
        $rows = $payload['tables'][$key] ?? null;
        if (!is_array($rows) || !$rows) {
            return $map;
        }

        $table = self::tableMap()[$key] ?? '';
        $name  = $wpdb->prefix . $table;
        if ($table === '' || $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $name)) !== $name) {
            $result['errors'][] = "table {$key} not present on this site";
            return $map;
        }

        $inserted = 0;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $sourceId = isset($row['id']) ? (int) $row['id'] : 0;
            unset($row['id']);

            /* Snippet code arrives in the clear — it has to, because the
               source's ciphertext is unreadable here (see decryptSnippetRows).
               Put it back under THIS install's key before it is written, so
               nothing is stored unencrypted at rest, and rewrite the hash from
               the plaintext because that is what the executor compares against
               after it decrypts. */
            if ($key === 'snippets') {
                $row = self::reencryptSnippetRow($row);
            }

            foreach ($refs as $column => $refMap) {
                if (!empty($row[$column]) && isset($refMap[(int) $row[$column]])) {
                    $row[$column] = $refMap[(int) $row[$column]];
                }
            }

            if ($wpdb->insert($name, $row) !== false) {
                $inserted++;
                if ($sourceId) {
                    $map[$sourceId] = (int) $wpdb->insert_id;
                }
            }
        }

        $result['tables'][$key] = $inserted;
        return $map;
    }

    /**
     * One arriving snippet row, encrypted under this install's key.
     *
     * Only PHP is encrypted at rest — CSS and JavaScript snippets are stored
     * plain by `SnippetRepository`, and encrypting them here would make them
     * unreadable to every other caller of the table.
     *
     * A row that arrives still marked encrypted came from an OLDER source that
     * does not know to decrypt on the way out. Its code cannot be recovered on
     * this install, and there is nothing useful to do about it here except
     * leave it exactly as it is: the row stays, the snippet does not run, and
     * the executor's own integrity check is what says so.
     *
     * @param  array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function reencryptSnippetRow(array $row): array {
        if ((int) ($row['is_encrypted'] ?? 0) === 1) {
            return $row;
        }
        if ((string) ($row['language'] ?? '') !== 'php') {
            return $row;
        }

        $code = (string) ($row['code'] ?? '');
        if ($code === '') {
            return $row;
        }

        $row['code']         = Security::encrypt($code);
        $row['code_hash']    = CodeValidator::generateHash($code);
        $row['is_encrypted'] = 1;

        return $row;
    }

    /** See Transfer\IdRemapper::widgetIds — one pass, never chained. */
    private static function remapWidgetIds(string $content, array $widgetMap): string {
        return IdRemapper::widgetIds($content, $widgetMap);
    }

    /**
     * Fetch one image from the source and attach it here.
     *
     * Only reached when the source cannot send its media library as files.
     */
    private static function sideloadImage(string $url, int $postId): int {
        if (!function_exists('media_sideload_image')) {
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';
        }
        /* A per-request timeout, because the default for a sideload is 300s and
           one unreachable image was enough to hold the whole transfer open until
           PHP killed it — after the destination had already been cleared. The
           filter is removed again immediately so this does not change the
           timeout for anything else on the request. */
        $cap = static function ($seconds) {
            return min((int) $seconds, self::MEDIA_FETCH_TIMEOUT);
        };
        add_filter('http_request_timeout', $cap, 99);
        try {
            $id = media_sideload_image($url, $postId, null, 'id');
        } finally {
            remove_filter('http_request_timeout', $cap, 99);
        }
        return is_wp_error($id) ? 0 : (int) $id;
    }
}
