import * as React from 'react';
import { TIPS, type Tip } from '../constants/tips';

/** How long after the user starts working the FIRST tip appears. */
const FIRST_TIP_DELAY_MS = 3 * 60 * 1000;
/** How long a tip stays up on its own. Closing it is the other way out.
 *
 *  Fifteen seconds, not two. Two was set when the strip was filler shown while
 *  the agent worked and the user was already looking at it; as an ambient hint
 *  it has to survive somebody glancing away, and a 60-character sentence that
 *  vanishes before it is read is the same as no tip at all. */
const VISIBLE_MS = 15 * 1000;
/** Gap between tips after the first. See the cadence note below before
 *  changing it — it is the number the catalogue-repeat arithmetic turns on. */
const REPEAT_EVERY_MS = 5 * 60 * 1000;

/**
 * The occasional platform tip above the composer (kanban #1290, part B).
 *
 * Rewritten from a while-you-wait filler into a session-paced hint (Atif). The
 * old version keyed everything off the run: 4s in, rotating every 9s, dying with
 * the turn. This one runs on the session's own clock instead — first tip three
 * minutes after work starts, then one every five minutes, each up for fifteen
 * seconds.
 *
 * WHAT THAT CADENCE COSTS, written down because it is not visible from three
 * constants: with 14 tips, a two-hour session sees about 23 of them and the
 * catalogue cycles roughly every 70 minutes, so a long sitting will repeat tips
 * it has already shown. That is chosen, not overlooked. The gap this replaced
 * was 90 minutes, which meant an ordinary session saw one tip and then nothing —
 * a hint nobody meets is not a hint. If the repeats start to grate the answer is
 * more tips or a longer gap, and the arithmetic to redo is right here.
 *
 * `active` is when a tip is ALLOWED on screen. Pass false while the Tasks panel
 * has work on it: the tip shares the stack with that panel, and a hint about
 * some other feature is not what belongs next to a checklist the user is
 * watching. Suppression does not cost the tip its turn — the schedule holds it
 * and it appears once the stack is clear again, otherwise a busy user would
 * never see one at all.
 *
 * Closing a tip closes THAT tip, not the feature: the next one still comes at
 * its own time. Nothing is persisted, so the schedule restarts with the session.
 */
export function useTips(active: boolean): { tip: Tip | null; dismiss: () => void } {
  /* Seeded randomly so two users don't march through the list in lockstep, and
     so a user who reloads mid-morning doesn't reopen on the one they just saw. */
  const [index, setIndex] = React.useState(() => Math.floor(Math.random() * TIPS.length));
  const [visible, setVisible] = React.useState(false);
  /* Bumped each time a tip has had its turn. It is what re-runs the scheduling
     effect for the NEXT tip — `visible` deliberately isn't a dependency, since
     re-running mid-display would tear down the timer that ends the display. */
  const [cycle, setCycle] = React.useState(0);
  /* When the next tip is due, on the session clock. Kept in a ref so being
     suppressed (or a re-render) can't reset the countdown. */
  const dueAtRef = React.useRef<number | null>(null);
  const hideTimerRef = React.useRef(0);

  /** This tip's turn is over: take it down and schedule the next. */
  const endTurn = React.useCallback(() => {
    window.clearTimeout(hideTimerRef.current);
    hideTimerRef.current = 0;
    setVisible(false);
    dueAtRef.current = Date.now() + REPEAT_EVERY_MS;
    setIndex((i) => (i + 1) % TIPS.length);
    setCycle((c) => c + 1);
  }, []);

  React.useEffect(() => {
    if (!active || TIPS.length === 0) {
      // Suppressed: take any tip down, but leave `dueAtRef` alone so the turn it
      // was owed survives until the stack is clear.
      setVisible(false);
      return;
    }

    // First activation of the session starts the clock.
    if (dueAtRef.current === null) dueAtRef.current = Date.now() + FIRST_TIP_DELAY_MS;

    const showTimer = window.setTimeout(() => {
      setVisible(true);
      hideTimerRef.current = window.setTimeout(endTurn, VISIBLE_MS);
    }, Math.max(0, dueAtRef.current - Date.now()));

    return () => {
      window.clearTimeout(showTimer);
      window.clearTimeout(hideTimerRef.current);
      hideTimerRef.current = 0;
      setVisible(false);
    };
  }, [active, cycle, endTurn]);

  /** The X on the banner. Ends this tip's turn early; the next still comes. */
  const dismiss = React.useCallback(() => {
    if (visible) endTurn();
  }, [visible, endTurn]);

  return { tip: visible ? TIPS[index] ?? null : null, dismiss };
}
