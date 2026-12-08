import { describe, expect, it } from 'vitest';
import { blockLabel, duplicateNode, getNode, insertNear, moveNode, moveTo, newBlock, removeNode, setProp, type Block } from './experienceTree';

const tree = (): Block => ({
  type: 'stack',
  children: [
    { type: 'heading', text: 'Title' },
    { type: 'card', children: [{ type: 'text', text: 'Inside' }, { type: 'button', label: 'Go', action: { do: 'next' } }] },
    { type: 'divider' },
  ],
});

describe('experience tree', () => {
  it('finds nodes by path', () => {
    expect(getNode(tree(), [1, 1])?.label).toBe('Go');
    expect(getNode(tree(), [5])).toBeNull();
  });

  it('sets and clears props without touching the original', () => {
    const t = tree();
    const next = setProp(t, [0], 'text', 'New title');
    expect(getNode(next, [0])?.text).toBe('New title');
    expect(getNode(t, [0])?.text).toBe('Title');
    expect('level' in getNode(setProp(next, [0], 'level', ''), [0])!).toBe(false);
  });

  it('inserts inside a selected container, else after the selected block', () => {
    const into = insertNear(tree(), [1], newBlock('badge', []));
    expect(into.path).toEqual([1, 2]);
    const after = insertNear(tree(), [0], newBlock('text', []));
    expect(after.path).toEqual([1]);
    expect(getNode(after.root, [2])?.type).toBe('card');
  });

  it('moves among siblings and refuses to go past the ends', () => {
    const down = moveNode(tree(), [0], 1);
    expect(down.path).toEqual([1]);
    expect(getNode(down.root, [0])?.type).toBe('card');
    expect(moveNode(tree(), [0], -1).path).toEqual([0]);
  });

  it('drags a block to another container and never into itself', () => {
    const moved = moveTo(tree(), [2], [1, 0]);
    expect(getNode(moved.root, [1, 0])?.type).toBe('divider');
    expect(moved.root.children).toHaveLength(2);
    const self = moveTo(tree(), [1], [1, 0]);
    expect(self.root).toEqual(tree());
    const later = moveTo(tree(), [0], [2]);
    expect(getNode(later.root, [1])?.type).toBe('heading');
  });

  it('duplicates without copying the id, removes, and labels', () => {
    const t = setProp(tree(), [0], 'id', 'title');
    const dup = duplicateNode(t, [0]);
    expect(getNode(dup.root, [1])?.id).toBeUndefined();
    expect(removeNode(tree(), [1]).children).toHaveLength(2);
    expect(blockLabel({ type: 'button', label: 'Get my assessment' })).toBe('Get my assessment');
    expect(newBlock('results', ['shop_products']).tool).toBe('shop_products');
  });
});

describe('editor error paths', () => {
  it('turns a validator path into the block to select', async () => {
    const { errorPath } = await import('./ExperienceEditor');
    expect(errorPath('root.children[0].children[2].text: needs text')).toEqual([0, 2]);
    expect(errorPath('root: an experience needs a root block')).toEqual([]);
    expect(errorPath('placement: one of inline…')).toBeNull();
  });
});
