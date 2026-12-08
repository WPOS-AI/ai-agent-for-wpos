import { useSyncExternalStore } from 'react';
import { appDirection, subscribeAppDirection, type TextDirection } from '../utils/direction';

/**
 * The app's layout direction, re-rendering when Settings → Language switches
 * it. Components whose direction lives in JS (transforms, pointer maths)
 * stay correct after a live switch because App subscribes to this.
 */
export function useAppDirection(): TextDirection {
  return useSyncExternalStore(subscribeAppDirection, appDirection, () => 'ltr');
}
