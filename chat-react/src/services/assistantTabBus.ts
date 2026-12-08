/**
 * "+ New assistant" opens the setup wizard in its own right-panel tab, like a file
 * opens in one. The Site Agents panel and the right panel's tab strip live in
 * different parts of the tree, so they talk through this tiny bus instead of
 * threading props through the shell.
 *
 *   open()     Site Agents panel -> tab strip: add and focus the wizard tab.
 *   close()    the wizard (X, or after Go live) -> tab strip: remove it.
 *   created()  the wizard -> Site Agents panel: an assistant was made, reload.
 */
type Listener = () => void;

const openers = new Set<Listener>();
const closers = new Set<Listener>();
const creators = new Set<Listener>();

const subscribe = (set: Set<Listener>) => (l: Listener) => {
  set.add(l);
  return () => { set.delete(l); };
};

export const assistantTabBus = {
  open: () => openers.forEach((l) => l()),
  close: () => closers.forEach((l) => l()),
  created: () => creators.forEach((l) => l()),
  onOpen: subscribe(openers),
  onClose: subscribe(closers),
  onCreated: subscribe(creators),
};
