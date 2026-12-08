import type { TodoItem } from '../types';
import type { TodoSubStep } from '../hooks/useTodosWithSubSteps';
import type { TaskItem } from '../components/chat/NotificationStack';

const STATUS_LABEL_KEY: Record<TodoItem['status'], string> = {
  in_progress: 'chat.task.status.inProgress',
  completed: 'chat.task.status.completed',
  pending: 'chat.task.status.pending',
};

/**
 * Turn the live todo list into the Tasks panel's row shape — the composer
 * pill (ChatInput → NotificationStack's TasksBlock) builds its rows from
 * this. Running first, then pending, then completed.
 *
 * `content` is a todo's title. `activeForm` here is NOT the agent's own
 * phrasing — useTodosWithSubSteps always overwrites it with a computed
 * progress subtitle ("3 of 5 steps · started 2m ago", "Finished in 4m"), so
 * it's still informative even though it isn't a title. A block/TodoWrite
 * update that retitles a task mid-turn and leaves `content` blank for that
 * snapshot used to render the row as a bare spinner with no text at all
 * (kanban #1976): falling back to activeForm, then a plain translated status
 * word, means the row always carries SOME text.
 */
export function toTaskItems(
  currentTodos: TodoItem[],
  subStepsByTodo: Record<string, TodoSubStep[]>,
  translate: (key: string) => string,
): TaskItem[] {
  const rank = (s: string) => (s === 'in_progress' ? 0 : s === 'pending' ? 1 : 2);
  return [...currentTodos]
    .sort((a, b) => rank(a.status) - rank(b.status))
    .map((t): TaskItem => ({
      text: t.content || t.activeForm || translate(STATUS_LABEL_KEY[t.status]),
      status: t.status === 'in_progress' ? 'running' : t.status === 'completed' ? 'completed' : 'pending',
      // The subtitle pill shows activeForm on hover — skip it here when it was
      // just promoted to the title above, so the row doesn't repeat itself.
      subtitle: t.content ? t.activeForm : undefined,
      subSteps: (subStepsByTodo[t.content] ?? []).map((s) => ({
        text: s.content,
        status: s.status,
        durationLabel: s.durationLabel,
      })),
    }));
}
