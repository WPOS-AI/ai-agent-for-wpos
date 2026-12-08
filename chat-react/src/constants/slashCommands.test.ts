/**
 * Pins the `/` command catalogue (kanban #1290).
 *
 * Atif's requirement: "everything in my system should show, and it must
 * properly work." The second half is the one a test can defend — a palette
 * whose rows open nothing is worse than no palette, because the user has now
 * been told the feature exists. So these check that every entry is wired to a
 * real action, and that filtering surfaces the command a user would expect.
 */
import { describe, expect, it } from 'vitest';
import { SLASH_COMMANDS, filterSlashCommands } from './slashCommands';

const names = () => SLASH_COMMANDS.map((c) => c.name);

describe('the catalogue', () => {
  it('has no duplicate command names', () => {
    expect(new Set(names()).size).toBe(names().length);
  });

  it('gives every command something to actually do', () => {
    for (const c of SLASH_COMMANDS) {
      expect(c.action, `/${c.name} has no action`).toBeTruthy();
      expect(
        ['panel', 'action', 'submenu', 'link'],
        `/${c.name} has an unknown action kind`,
      ).toContain(c.action.kind);
    }
  });

  it('describes every command, so the row is never a bare name', () => {
    for (const c of SLASH_COMMANDS) {
      expect(c.description.trim().length, `/${c.name} has no description`).toBeGreaterThan(0);
    }
  });

  it('uses plain lowercase names that are typeable without shift', () => {
    for (const c of SLASH_COMMANDS) {
      expect(c.name, `/${c.name} is not typeable as-is`).toMatch(/^[a-z][a-z-]*$/);
    }
  });
});

describe('availability while a run is in flight', () => {
  it('offers /stop only when something is actually running', () => {
    expect(filterSlashCommands('', { isRunning: false }).map((c) => c.name)).not.toContain('stop');
    expect(filterSlashCommands('', { isRunning: true }).map((c) => c.name)).toContain('stop');
  });

  it('hides the commands that would cut a running task off at the knees', () => {
    /* /clear and /compact tear down or rewrite the context the run is using.
       Offering them mid-run invites the user to destroy their own work. */
    const running = filterSlashCommands('', { isRunning: true }).map((c) => c.name);
    expect(running).not.toContain('clear');
    expect(running).not.toContain('compact');

    const idle = filterSlashCommands('', { isRunning: false }).map((c) => c.name);
    expect(idle).toContain('clear');
    expect(idle).toContain('compact');
  });
});

describe('filtering', () => {
  it('ranks a name match above a description-only match', () => {
    /* "model" is a command name AND appears in /settings' description
       ("Model, connectors, handoff…"). The command itself must win — a user
       typing the exact name should never have to scroll past a command that
       merely mentions it. */
    const out = filterSlashCommands('model', { isRunning: false }).map((c) => c.name);
    expect(out[0]).toBe('model');
    expect(out).toContain('settings');
    expect(out.indexOf('model')).toBeLessThan(out.indexOf('settings'));
  });

  it('narrows as the query gets more specific', () => {
    /* "p" genuinely matches both /preview and /playbook, so either may lead.
       Two more characters have to disambiguate. */
    const loose = filterSlashCommands('p', { isRunning: false }).map((c) => c.name);
    expect(loose).toEqual(expect.arrayContaining(['preview', 'playbook']));

    const tight = filterSlashCommands('pla', { isRunning: false }).map((c) => c.name);
    expect(tight[0]).toBe('playbook');
    expect(tight).not.toContain('preview');
  });

  it('finds a command by what it does, not just its name', () => {
    // Nobody guesses "connectors" from the word integrations — keywords bridge it.
    expect(filterSlashCommands('integrations', { isRunning: false }).map((c) => c.name))
      .toContain('connectors');
    expect(filterSlashCommands('history', { isRunning: false }).map((c) => c.name))
      .toContain('resume');
  });

  it('matches case-insensitively', () => {
    expect(filterSlashCommands('SETTINGS', { isRunning: false }).map((c) => c.name))
      .toContain('settings');
  });

  it('returns everything available for an empty query', () => {
    expect(filterSlashCommands('', { isRunning: false }).length)
      .toBe(SLASH_COMMANDS.filter((c) => !c.requiresRun).length);
  });

  it('returns nothing rather than guessing on a miss', () => {
    expect(filterSlashCommands('zzzznotacommand', { isRunning: false })).toEqual([]);
  });
});

describe('the commands Atif asked for by name', () => {
  it('offers /resume, and it opens a chooser rather than guessing a conversation', () => {
    const resume = SLASH_COMMANDS.find((c) => c.name === 'resume');
    expect(resume).toBeDefined();
    expect(resume!.action).toEqual({ kind: 'submenu', submenu: 'resume' });
  });
});

/**
 * Every panel command must land somewhere the user can see.
 *
 * This is the half of "it must properly work" that isn't obvious from the
 * catalogue: RightPanel renders the body of the ACTIVE TAB, and the active tab
 * is derived from the view by `fixedTabForView`. Set a view that map doesn't
 * cover and the tab never changes, so the panel opens onto whatever was already
 * selected — the launcher, usually. Four commands shipped exactly that way
 * (/plan, /moodboard, /search, and /files pointing at 'code-files', a view with
 * no pill AND no body case), plus /preview using the generic 'activity' view.
 */
const VIEWS_WITH_A_TAB = new Set([
  // Preview pill
  'page-preview', 'widget-preview', 'external-embed', 'widget-embed', 'tasks',
  // Files pill
  'media', 'artifact-preview',
  // One pill each
  'design-system', 'playbook', 'skills', 'connectors', 'settings',
  'site-tree', 'support', 'bug',
]);

describe('every panel command opens a panel that actually renders', () => {
  it('routes each one to a view that resolves to a tab pill', () => {
    for (const c of SLASH_COMMANDS) {
      if (c.action.kind !== 'panel') continue;
      expect(
        VIEWS_WITH_A_TAB.has(c.action.panel as string),
        `/${c.name} opens '${c.action.panel}', which no tab pill claims — the panel ` +
        'will keep showing whatever tab was already selected. Give the view a pill ' +
        'in RightPanel (fixedTabForView) before listing it here.',
      ).toBe(true);
    }
  });

  it('sends /files to the gallery the "Files" pill actually shows', () => {
    const files = SLASH_COMMANDS.find((c) => c.name === 'files');
    expect(files?.action, "'code-files' has no pill and no body case").toEqual({
      kind: 'panel',
      panel: 'media',
    });
  });

  it('still finds the Files panel under its old name', () => {
    expect(
      filterSlashCommands('library', { isRunning: false, hidden: [] }).map((c) => c.name),
      'renaming a command must not strip the muscle memory for the old one',
    ).toContain('files');
  });

  it('opens the preview surface, not the empty activity view', () => {
    const preview = SLASH_COMMANDS.find((c) => c.name === 'preview');
    expect(
      preview?.action,
      "'activity' resolves to no tab, so /preview used to open the New-tab launcher",
    ).toEqual({ kind: 'panel', panel: 'page-preview' });
  });
});

describe('panels the handover has withheld', () => {
  /* The switches gate the launcher, the tab pills, universal search and the
     ?settings= deep link. The palette arrived as a fifth route and gated none
     of them, so a client whose agency had switched Connectors off could still
     type /connectors and open it. */
  it('drops a withheld panel from the palette entirely', () => {
    const out = filterSlashCommands('', { isRunning: false, hidden: ['connectors'] })
      .map((c) => c.name);

    expect(out, 'a withheld panel is not offered').not.toContain('connectors');
    expect(out, 'and the rest of the palette is untouched').toContain('settings');
  });

  it('withholds it however the user searches for it', () => {
    expect(
      filterSlashCommands('integrations', { isRunning: false, hidden: ['connectors'] }),
      'the keyword route must not walk around the gate either',
    ).toEqual([]);
  });

  it('gates the branding panel, which its own body used to miss', () => {
    /* The body gate was keyed by tab id ('branding-kit') instead of view
       ('design-system'), so of the ten surfaces this was the one whose panel
       never checked its own switch. Both now read panelKeyForView. */
    expect(
      filterSlashCommands('', { isRunning: false, hidden: ['branding-kit'] }).map((c) => c.name),
    ).not.toContain('branding');
  });

  it('leaves everything available when nothing is withheld', () => {
    const out = filterSlashCommands('', { isRunning: false, hidden: [] }).map((c) => c.name);
    expect(out).toEqual(expect.arrayContaining(['connectors', 'settings', 'branding', 'files']));
  });
});
