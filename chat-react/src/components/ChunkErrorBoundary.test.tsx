/**
 * A lazy panel that fails to load must fail inside its own panel. Without a
 * boundary, React 18 unmounts the whole root and the Command Center goes blank.
 */
import '@testing-library/jest-dom/vitest';
import * as React from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen } from '@testing-library/react';
import { ChunkErrorBoundary } from './ChunkErrorBoundary';

afterEach(() => { cleanup(); vi.restoreAllMocks(); });

describe('ChunkErrorBoundary', () => {
  it('keeps a failed lazy panel from blanking the rest of the app', async () => {
    vi.spyOn(console, 'error').mockImplementation(() => {});
    const Broken = React.lazy(() => Promise.reject(new Error('chunk 404')));
    render(
      <div>
        <p>composer</p>
        <ChunkErrorBoundary label="The widget">
          <React.Suspense fallback={<span>loading</span>}><Broken /></React.Suspense>
        </ChunkErrorBoundary>
      </div>,
    );
    expect(await screen.findByRole('alert')).toHaveTextContent("The widget couldn't load");
    expect(screen.getByRole('button', { name: 'Reload page' })).toBeInTheDocument();
    expect(screen.getByText('composer'), 'the rest of the app must stay mounted').toBeInTheDocument();
  });

  it('renders its children when nothing fails', () => {
    render(<ChunkErrorBoundary><span>fine</span></ChunkErrorBoundary>);
    expect(screen.getByText('fine')).toBeInTheDocument();
    expect(screen.queryByRole('alert')).toBeNull();
  });
});
