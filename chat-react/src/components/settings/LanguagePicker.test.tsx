/**
 * Settings → Language dropdown.
 *
 * Regression: the option list used to render inside the Language card and
 * was painted UNDER the Settings cards that follow it, so clicking most
 * languages hit the next card and nothing was saved. The list now renders in
 * the portal layer, outside every card.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import '@testing-library/jest-dom/vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { LanguagePicker } from './LanguagePicker';
import { PORTAL_ROOT_ID } from '../../utils/direction';
import { LANGUAGES } from '../../i18n/languages';
import { translatedLanguages } from '../../i18n';

const card = () => document.getElementById('card')!;

beforeEach(() => {
  document.body.innerHTML = '<div id="wpos-chat-root" dir="ltr"><div id="card"></div></div>';
});
afterEach(() => {
  cleanup();
  document.body.innerHTML = '';
});

const renderPicker = (onChange = vi.fn(), value = 'auto') => {
  render(<LanguagePicker value={value} wordpressLocale="en_US" onChange={onChange} />, { container: card() });
  return onChange;
};
const openMenu = () => fireEvent.click(screen.getByRole('button', { name: 'Language' }));

describe('LanguagePicker', () => {
  it('shows Auto with the WordPress language by default', () => {
    renderPicker();
    expect(screen.getByRole('button', { name: 'Language' })).toHaveTextContent('Auto (English)');
  });

  it('renders the list outside the settings card, in the portal layer', () => {
    renderPicker();
    openMenu();
    const listbox = screen.getByRole('listbox');
    expect(card()).not.toContainElement(listbox);
    expect(document.getElementById(PORTAL_ROOT_ID)).toContainElement(listbox);
    expect((listbox.parentElement as HTMLElement).style.position).toBe('fixed');
  });

  it('lists languages under their native names and filters by English name', () => {
    renderPicker();
    openMenu();
    expect(screen.getByRole('option', { name: 'اردو' })).toBeInTheDocument();
    fireEvent.change(screen.getByRole('textbox', { name: 'Search languages' }), { target: { value: 'urdu' } });
    const names = screen.getAllByRole('option').map((o) => o.textContent);
    expect(names).toEqual(['اردو']);
  });

  it('picking a language reports its code and closes the list', () => {
    const onChange = renderPicker();
    openMenu();
    fireEvent.click(screen.getByRole('option', { name: 'اردو' }));
    expect(onChange).toHaveBeenCalledWith('ur');
    expect(screen.queryByRole('listbox')).toBeNull();
  });

  it('a press outside closes it without picking', () => {
    const onChange = renderPicker();
    openMenu();
    fireEvent.pointerDown(card());
    expect(screen.queryByRole('listbox')).toBeNull();
    expect(onChange).not.toHaveBeenCalled();
  });

  it('shows the chosen language on the trigger', () => {
    renderPicker(vi.fn(), 'ur');
    expect(screen.getByRole('button', { name: 'Language' })).toHaveTextContent('اردو');
  });
});

describe('LanguagePicker alignment with its trigger', () => {
  const rect = (left: number, width: number) => ({ left, right: left + width, width, top: 100, bottom: 140, height: 40, x: left, y: 100, toJSON: () => ({}) }) as DOMRect;
  const mockTrigger = (left: number, width: number) => {
    const real = HTMLElement.prototype.getBoundingClientRect;
    vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function (this: HTMLElement) {
      return this.getAttribute('aria-haspopup') === 'listbox' ? rect(left, width) : real.call(this);
    });
  };
  afterEach(() => vi.restoreAllMocks());

  const menu = () => screen.getByRole('listbox').parentElement as HTMLElement;

  it('is exactly as wide as the trigger and sits on the same left and right edges', () => {
    Object.defineProperty(window, 'innerWidth', { value: 1200, configurable: true });
    mockTrigger(73, 240);
    renderPicker();
    openMenu();
    expect(menu().style.width).toBe('240px');
    expect(menu().style.left).toBe('73px');
  });

  it('edge-aligns on the inline end when the trigger is narrower than the minimum menu width', () => {
    Object.defineProperty(window, 'innerWidth', { value: 1200, configurable: true });
    mockTrigger(300, 150);
    renderPicker();
    openMenu();
    expect(menu().style.width).toBe('200px');
    // right edges meet: trigger right (450) - menu width (200)
    expect(menu().style.left).toBe('250px');
  });

  it('never grows to the old fixed 280px', () => {
    Object.defineProperty(window, 'innerWidth', { value: 1200, configurable: true });
    mockTrigger(73, 240);
    renderPicker();
    openMenu();
    expect(menu().style.width).not.toBe('280px');
  });

  it("puts the option text on the trigger's 12px padding (6px menu + 6px row), so label and chevron line up", () => {
    renderPicker();
    openMenu();
    expect(screen.getByRole('button', { name: 'Language' }).style.padding).toBe('0px 12px');
    expect(menu().style.padding).toBe('6px');
    for (const option of screen.getAllByRole('option')) {
      expect(option.className).toContain('px-[6px]');
      expect(option.className).not.toContain('px-[10px]');
    }
  });

  it('marks the trigger with the class its focus styling hangs on', () => {
    renderPicker();
    expect(screen.getByRole('button', { name: 'Language' }).classList.contains('ewb-lang-trigger')).toBe(true);
  });
});

describe('LanguagePicker offers only languages that have a translation', () => {
  const optionNames = () => screen.getAllByRole('option').map((o) => o.textContent);
  const shipped = () => new Set(translatedLanguages());
  const offered = () => LANGUAGES.filter((l) => shipped().has(l.code));

  it('lists Auto plus exactly the languages with a catalog, in the table order', () => {
    renderPicker();
    openMenu();
    expect(optionNames()).toEqual(['Auto (English)', ...offered().map((l) => l.nativeName)]);
  });

  it('keeps English and the translated languages', () => {
    renderPicker();
    openMenu();
    const names = optionNames();
    for (const native of ['English', 'العربية', 'اردو', 'हिन्दी', 'Français', 'עברית', 'فارسی', 'Español', '简体中文', 'Deutsch']) {
      expect(names).toContain(native);
    }
  });

  it('does not list languages that would only fall back to English', () => {
    renderPicker();
    openMenu();
    const names = optionNames();
    for (const language of LANGUAGES.filter((l) => !shipped().has(l.code))) {
      expect(names, `${language.englishName} has no catalog`).not.toContain(language.nativeName);
    }
    // And a few by name, so this cannot pass by the catalog check going wrong.
    for (const hidden of ['日本語', 'Português (Brasil)', 'Italiano', 'Русский', '繁體中文']) expect(names).not.toContain(hidden);
    expect(names.length).toBe(offered().length + 1);
  });

  it('search cannot find a hidden language, and still finds a shown one', () => {
    renderPicker();
    openMenu();
    const search = screen.getByRole('textbox', { name: 'Search languages' });
    fireEvent.change(search, { target: { value: 'japanese' } });
    expect(screen.queryAllByRole('option')).toHaveLength(0);
    fireEvent.change(search, { target: { value: 'hindi' } });
    expect(optionNames()).toEqual(['हिन्दी']);
  });

  it('picking an offered language still reports its code', () => {
    const onChange = renderPicker();
    openMenu();
    fireEvent.click(screen.getByRole('option', { name: 'Deutsch' }));
    expect(onChange).toHaveBeenCalledWith('de');
  });

  it('Auto names the WordPress language when it is offered', () => {
    render(<LanguagePicker value="auto" wordpressLocale="fr_FR" onChange={vi.fn()} />, { container: card() });
    expect(screen.getByRole('button', { name: 'Language' })).toHaveTextContent('Auto (Français)');
  });

  it('Auto names English, not a language that is not offered', () => {
    for (const locale of ['pt_BR', 'ja', 'zh_TW', 'xx_YY']) {
      cleanup();
      render(<LanguagePicker value="auto" wordpressLocale={locale} onChange={vi.fn()} />, { container: card() });
      expect(screen.getByRole('button', { name: 'Language' }), locale).toHaveTextContent('Auto (English)');
    }
  });

  it('a previously stored hidden language still shows on the trigger and changes nothing', () => {
    const onChange = renderPicker(vi.fn(), 'ja');
    expect(screen.getByRole('button', { name: 'Language' })).toHaveTextContent('日本語');
    openMenu();
    expect(screen.getAllByRole('option').some((o) => o.getAttribute('aria-selected') === 'true')).toBe(false);
    expect(onChange).not.toHaveBeenCalled();
  });
});
