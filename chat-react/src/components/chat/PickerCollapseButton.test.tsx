import * as React from 'react';
import { describe, it, expect, vi, afterEach } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { PickerCollapseButton } from './PickerCollapseButton';

afterEach(cleanup);

describe('PickerCollapseButton', () => {
  it('calls onClose when pressed', () => {
    const onClose = vi.fn();
    render(<PickerCollapseButton onClose={onClose} />);
    fireEvent.click(screen.getByTestId('picker-collapse'));
    expect(onClose).toHaveBeenCalledTimes(1);
  });
});
