import { describe, expect, it } from 'vitest';
import { advanceStaleTodos, enforceSequentialTasks, fallbackSubSteps, taskPhase, toolPhase } from './useTodosWithSubSteps';

const todo = (content: string, status: 'pending' | 'in_progress' | 'completed') => ({ content, status });
const tool = (name: string, displayName = name) => ({ name, displayName, status: 'success' });
const turn = (...tools: Array<ReturnType<typeof tool>>) => [{ role: 'assistant', tools }] as any;
const list = () => [
  todo('Check site info and existing theme', 'in_progress'),
  todo('Build the landing page widget', 'pending'),
  todo('Create the Elementor page and place the widget', 'pending'),
  todo('Verify with a screenshot', 'pending'),
];
const statuses = (t: Array<{ status: string }>) => t.map((x) => x.status);

describe('phase mapping', () => {
  it('places the real tool names', () => {
    expect(toolPhase(tool('mcp__x__list_widgets', 'Listing widgets'))).toBe('inspect');
    expect(toolPhase(tool('create_widget', 'Creating widget'))).toBe('widget');
    expect(toolPhase(tool('test_widget_render', 'Testing widget'))).toBe('widget');
    expect(toolPhase(tool('create_page', 'Creating page'))).toBe('page');
    expect(toolPhase(tool('add_widget_to_page', 'Add Widget To Page'))).toBe('page');
    expect(toolPhase(tool('preview_page', 'Preview Page'))).toBe('verify');
    expect(toolPhase(tool('Read', 'Read'))).toBe('inspect');
  });
  it('places the real task wording', () => {
    expect(list().map((t) => taskPhase(t.content))).toEqual(['inspect', 'widget', 'page', 'verify']);
  });
});

describe('image and CSS wording', () => {
  it('places image generation, diagnostics and CSS work', () => {
    expect(toolPhase(tool('fal_text_to_image', 'Fal Text To Image'))).toBe('media');
    expect(toolPhase(tool('wp_diagnostics', 'Wp Diagnostics'))).toBe('inspect');
    expect(toolPhase(tool('update_widget_css', 'Update Widget Css'))).toBe('widget');
    expect(taskPhase('Watch page: generate images')).toBe('media');
    expect(taskPhase('Coffee page: write CSS for new sections')).toBe('widget');
    expect(taskPhase('Watch page: create Elementor page + add widget')).toBe('page');
  });
  it('moves from generating images to building the widget', () => {
    const l = [todo('Watch page: generate images', 'in_progress'), todo('Watch page: build widget', 'pending'), todo('Watch page: create Elementor page + add widget', 'pending'), todo('Verify both pages', 'pending')];
    const out = advanceStaleTodos(l, turn(tool('fal_text_to_image', 'Fal Text To Image'), tool('create_widget', 'Creating widget')), 0, true);
    expect(statuses(out)).toEqual(['completed', 'in_progress', 'pending', 'pending']);
  });
});

describe('a task that spans phases', () => {
  it('moves to "add widgets to page and verify" once page tools run', () => {
    const l = [
      todo('Create page + generate project images', 'completed'),
      todo('Build hero + projects widget', 'in_progress'),
      todo('Build about/skills + testimonials/contact widgets', 'pending'),
      todo('Add widgets to page and verify', 'pending'),
    ];
    const out = advanceStaleTodos(l, turn(tool('create_widget', 'Creating widget'), tool('add_widget_to_page', 'Add Widget To Page')), 0, true);
    expect(statuses(out)).toEqual(['completed', 'completed', 'completed', 'in_progress']);
  });
});

describe('a list in an unusual order', () => {
  it('follows the tools even when verify is listed before the page step', () => {
    const l = [
      todo('Scaffold landing page widget', 'in_progress'),
      todo('Write hero, stats, services, process, testimonials, FAQ, CTA', 'pending'),
      todo('Sync and test render', 'pending'),
      todo('Create Elementor page and add widget', 'pending'),
    ];
    const out = advanceStaleTodos(l, turn(tool('create_widget', 'Creating widget'), tool('add_widget_to_page', 'Add Widget To Page'), tool('preview_page', 'Preview Page')), 0, true);
    expect(statuses(out)).toEqual(['completed', 'completed', 'in_progress', 'completed']);
  });
});

describe('advanceStaleTodos', () => {
  it('follows the latest tool when the agent never updated the list', () => {
    const out = advanceStaleTodos(list(), turn(tool('list_pages', 'Listing pages'), tool('create_widget', 'Creating widget'), tool('create_page', 'Creating page')), 0, true);
    expect(statuses(out)).toEqual(['completed', 'completed', 'in_progress', 'pending']);
  });
  it('reaches the verify task on a preview', () => {
    const out = advanceStaleTodos(list(), turn(tool('create_widget', 'Creating widget'), tool('add_widget_to_page', 'Add Widget To Page'), tool('preview_page', 'Preview Page')), 0, true);
    expect(statuses(out)).toEqual(['completed', 'completed', 'completed', 'in_progress']);
  });
  it('leaves a correct list alone', () => {
    const l = list();
    expect(advanceStaleTodos(l, turn(tool('list_pages', 'Listing pages')), 0, true)).toEqual(l);
  });
  it('never moves backward from what the agent wrote', () => {
    const l = [todo('a check of site info', 'completed'), todo('Build widget', 'completed'), todo('Create the page', 'in_progress'), todo('Verify', 'pending')];
    expect(advanceStaleTodos(l, turn(tool('create_widget', 'Creating widget')), 0, true)).toEqual(l);
  });
  it('does nothing when idle, or when a task cannot be placed', () => {
    expect(advanceStaleTodos(list(), turn(tool('preview_page', 'Preview Page')), 0, false)).toEqual(list());
    const odd = [todo('Do the thing', 'in_progress'), todo('Do another thing', 'pending')];
    expect(advanceStaleTodos(odd, turn(tool('create_page', 'Creating page')), 0, true)).toEqual(odd);
  });
  it('holds after a reload, because it reads the whole turn', () => {
    const out = advanceStaleTodos(list(), turn(tool('create_widget', 'Creating widget'), tool('test_widget_render', 'Testing widget')), 0, true);
    expect(statuses(out)).toEqual(['completed', 'in_progress', 'pending', 'pending']);
  });
});

describe('an early look at the existing site does not over-count', () => {
  it('a screenshot before anything is built does not fix the panel at "last task running"', () => {
    const out = advanceStaleTodos(
      list(),
      turn(tool('take_screenshot', 'Take Screenshot'), tool('get_site_info', 'Get Site Info'), tool('create_widget', 'Creating widget')),
      0,
      true,
    );
    expect(statuses(out)).toEqual(['completed', 'in_progress', 'pending', 'pending']);
  });

  it('a verify tool counts once a page has been built', () => {
    const out = advanceStaleTodos(list(), turn(tool('create_page', 'Creating page'), tool('take_screenshot', 'Take Screenshot')), 0, true);
    expect(statuses(out)).toEqual(['completed', 'completed', 'completed', 'in_progress']);
  });

  it('only the work after the latest list counts', () => {
    const sorted = [
      { role: 'assistant', tools: [tool('create_page', 'Creating page')] },
      { role: 'assistant', tools: [] },
      { role: 'assistant', tools: [tool('Read', 'Read')] },
    ] as any;
    // the agent rewrote its list at message 1: earlier page work no longer holds it ahead
    expect(statuses(advanceStaleTodos(list(), sorted, 1, true))).toEqual(statuses(list()));
  });
});

describe('progress is a ratchet, not the latest tool', () => {
  it('does not swing back when an early-phase tool follows a late-phase one', () => {
    // verify-phase tool ran, then a lookup (inspect). The list must not fall back to "1 running, 3 queued".
    const afterVerify = advanceStaleTodos(list(), turn(tool('create_page', 'Creating page'), tool('preview_page', 'Preview Page')), 0, true);
    const afterLookup = advanceStaleTodos(
      list(),
      turn(tool('create_page', 'Creating page'), tool('preview_page', 'Preview Page'), tool('Read', 'Read')),
      0,
      true,
    );
    expect(statuses(afterVerify)).toEqual(['completed', 'completed', 'completed', 'in_progress']);
    expect(statuses(afterLookup)).toEqual(statuses(afterVerify));
  });

  it('never gives back completed tasks over a whole run of bouncing tools', () => {
    const run = [
      tool('create_widget', 'Creating widget'),
      tool('create_page', 'Creating page'),
      tool('Read', 'Read'),
      tool('create_widget', 'Creating widget'),
    ];
    let prevDone = 0;
    for (let n = 1; n <= run.length; n++) {
      const out = advanceStaleTodos(list(), turn(...run.slice(0, n)), 0, true);
      const done = out.filter((t) => t.status === 'completed').length;
      expect(done).toBeGreaterThanOrEqual(prevDone);
      expect(out.filter((t) => t.status === 'in_progress').length).toBeLessThanOrEqual(1);
      prevDone = done;
    }
  });
});

describe('tasks run in order (#1943)', () => {
  it('with several tasks in progress, only the first unfinished one runs', () => {
    const out = enforceSequentialTasks(
      [todo('A', 'completed'), todo('B', 'in_progress'), todo('C', 'in_progress'), todo('D', 'in_progress')],
      true,
    );
    expect(statuses(out)).toEqual(['completed', 'in_progress', 'pending', 'pending']);
  });
  it('leaves a single running task, a finished run and an empty list alone', () => {
    const one = [todo('A', 'completed'), todo('B', 'in_progress')];
    expect(enforceSequentialTasks(one, true)).toBe(one);
    const many = [todo('A', 'in_progress'), todo('B', 'in_progress')];
    expect(enforceSequentialTasks(many, false)).toBe(many);
    expect(enforceSequentialTasks([], true)).toEqual([]);
  });
  it('a tool already shown under an earlier task is not repeated under a later one', () => {
    const sorted = turn(tool('list_sites'), tool('generate_image'), tool('preview_page'));
    const claimed = new Set<string>(['0:0']);
    const steps = fallbackSubSteps('Something unplaceable', sorted, 0, claimed);
    expect(steps).toHaveLength(2);
    // and an unplaceable task claims what it shows, so a later one cannot repeat it
    expect(fallbackSubSteps('Another unplaceable', sorted, 0, claimed)).toHaveLength(0);
  });
});
