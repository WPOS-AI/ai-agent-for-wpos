/* Pure operations on an experience's block tree, for the visual editor.
   A path is the list of child indexes from the root: [] is the root,
   [1, 0] is the first child of the root's second child. Every operation
   returns a new tree; nothing is mutated. */

export interface Block {
  type: string;
  children?: Block[];
  [prop: string]: unknown;
}

export type Path = number[];

/** Block types that hold other blocks. */
export const CONTAINERS = ['stack', 'grid', 'card', 'split', 'tabs', 'steps'];

export function isContainer(b: Block | null | undefined): boolean {
  return !!b && CONTAINERS.includes(b.type);
}

export function getNode(root: Block, path: Path): Block | null {
  let n: Block | undefined = root;
  for (const i of path) {
    n = n?.children?.[i];
    if (!n) return null;
  }
  return n ?? null;
}

function clone<T>(v: T): T {
  return JSON.parse(JSON.stringify(v)) as T;
}

/** Replace the node at path with fn(node). */
export function updateNode(root: Block, path: Path, fn: (b: Block) => Block): Block {
  if (!path.length) return fn(clone(root));
  const next = clone(root);
  const parent = getNode(next, path.slice(0, -1));
  const i = path[path.length - 1];
  if (!parent?.children?.[i]) return next;
  parent.children[i] = fn(parent.children[i]);
  return next;
}

/** Set (or with undefined, remove) one prop of the node at path. */
export function setProp(root: Block, path: Path, key: string, value: unknown): Block {
  return updateNode(root, path, (b) => {
    const out = { ...b };
    if (value === undefined || value === '' || (Array.isArray(value) && !value.length && key !== 'children')) delete out[key];
    else out[key] = value;
    return out;
  });
}

export function removeNode(root: Block, path: Path): Block {
  if (!path.length) return root;
  const next = clone(root);
  const parent = getNode(next, path.slice(0, -1));
  parent?.children?.splice(path[path.length - 1], 1);
  return next;
}

/** Insert as child `index` of the container at parentPath (end when index is omitted). */
export function insertChild(root: Block, parentPath: Path, node: Block, index?: number): { root: Block; path: Path } {
  const next = clone(root);
  const parent = getNode(next, parentPath);
  if (!parent || !isContainer(parent)) return { root, path: parentPath };
  parent.children = parent.children ?? [];
  const at = index === undefined ? parent.children.length : Math.max(0, Math.min(parent.children.length, index));
  parent.children.splice(at, 0, clone(node));
  return { root: next, path: [...parentPath, at] };
}

/**
 * Where a new block goes given the selection: inside it when it is a
 * container, otherwise right after it in its parent.
 */
export function insertNear(root: Block, selected: Path, node: Block): { root: Block; path: Path } {
  const sel = getNode(root, selected);
  if (isContainer(sel)) return insertChild(root, selected, node);
  if (!selected.length) return { root, path: selected };
  return insertChild(root, selected.slice(0, -1), node, selected[selected.length - 1] + 1);
}

/** Move a node up (-1) or down (+1) among its siblings. */
export function moveNode(root: Block, path: Path, delta: number): { root: Block; path: Path } {
  if (!path.length) return { root, path };
  const parent = getNode(root, path.slice(0, -1));
  const i = path[path.length - 1];
  const j = i + delta;
  if (!parent?.children || j < 0 || j >= parent.children.length) return { root, path };
  const next = clone(root);
  const kids = getNode(next, path.slice(0, -1))!.children!;
  [kids[i], kids[j]] = [kids[j], kids[i]];
  return { root: next, path: [...path.slice(0, -1), j] };
}

/** Move a node to another place (drag and drop): before `target` among target's siblings. */
export function moveTo(root: Block, from: Path, target: Path): { root: Block; path: Path } {
  if (!from.length || !target.length) return { root, path: from };
  // Never into itself or its own descendants.
  if (target.length >= from.length && from.every((v, k) => target[k] === v)) return { root, path: from };
  const node = getNode(root, from);
  if (!node) return { root, path: from };
  let without = removeNode(root, from);
  // Removing shifts later siblings in the same parent left by one.
  const adjusted = [...target];
  const sameParent = from.length === target.length && from.slice(0, -1).every((v, k) => target[k] === v);
  if (sameParent && from[from.length - 1] < target[target.length - 1]) adjusted[adjusted.length - 1] -= 1;
  else if (from.length < target.length && from.slice(0, -1).every((v, k) => target[k] === v) && from[from.length - 1] < target[from.length - 1]) adjusted[from.length - 1] -= 1;
  const res = insertChild(without, adjusted.slice(0, -1), node, adjusted[adjusted.length - 1]);
  without = res.root;
  return { root: without, path: res.path };
}

export function duplicateNode(root: Block, path: Path): { root: Block; path: Path } {
  const node = getNode(root, path);
  if (!node || !path.length) return { root, path };
  const copy = clone(node);
  delete copy.id; // ids must stay unique
  return insertChild(root, path.slice(0, -1), copy, path[path.length - 1] + 1);
}

/** A sensible new block of a type, with its required props filled in. */
export function newBlock(type: string, tools: string[]): Block {
  const tool = tools[0];
  switch (type) {
    case 'stack': case 'grid': case 'card': return { type, children: [] };
    case 'split': return { type, children: [{ type: 'stack', children: [] }, { type: 'stack', children: [] }] };
    case 'tabs': return { type, labels: ['Tab 1', 'Tab 2'], children: [{ type: 'stack', children: [] }, { type: 'stack', children: [] }] };
    case 'steps': return { type, progress: true, children: [{ type: 'stack', children: [] }, { type: 'stack', children: [] }] };
    case 'heading': return { type, text: 'A heading', level: 2 };
    case 'text': return { type, text: 'Some text.' };
    case 'image': return { type, src: 'https://', alt: '' };
    case 'badge': return { type, text: 'New' };
    case 'divider': return { type };
    case 'spacer': return { type, size: 2 };
    case 'choice': return { type, var: 'choice', label: 'Pick one', layout: 'cards', options: [{ label: 'Option A', value: 'a' }, { label: 'Option B', value: 'b' }] };
    case 'input': return { type, var: 'field', label: 'Your answer' };
    case 'select': return { type, var: 'pick', label: 'Choose', options: [{ label: 'Option A', value: 'a' }] };
    case 'range': return { type, var: 'amount', label: 'How much?', min: 0, max: 100, step: 1 };
    case 'search': return { type, var: 'q', placeholder: 'Ask anything…', button: 'Ask', action: { do: 'chat', prompt: '{q}' } };
    case 'chat': return { type, height: 480 };
    case 'answer': return { type, prompt: 'Recommend something for me.', auto: true };
    case 'voice': return { type, label: 'Tap to talk' };
    case 'results': return tool ? { type, tool, layout: 'cards', limit: 6 } : { type, tool: '' };
    case 'cart': return { type, tool: tool ?? '', title: 'Your cart' };
    case 'button': return { type, label: 'Continue', action: { do: 'next' } };
    default: return { type };
  }
}

/** One line describing a block in the outline. */
export function blockLabel(b: Block): string {
  const pick = (k: string) => (typeof b[k] === 'string' && (b[k] as string).trim() ? String(b[k]) : '');
  const label = pick('text') || pick('label') || pick('title') || pick('prompt') || pick('placeholder') || pick('tool') || pick('var');
  return label.length > 48 ? `${label.slice(0, 47)}…` : label;
}
