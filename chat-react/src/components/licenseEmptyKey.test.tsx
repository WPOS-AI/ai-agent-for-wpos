/**
 * Pins that the license screen ANSWERS an empty Activate click.
 *
 * The bug this suite guards (Atif, QA: "license page — if I don't enter any
 * key it is not showing me a msg"): the button was disabled while the field
 * was empty, so the click never reached handleActivate and the sentence it
 * would have shown — "Paste your license key." — was unreachable. The screen
 * offered a field, a dead button, and an empty message slot, with nothing
 * anywhere saying what was missing.
 *
 * The contract now: an empty field is a state the screen SPEAKS about — a
 * standing hint before the click, the refusal after it. Disabled stays for the
 * one case that already has its sentence on screen: a key of the wrong kind.
 */
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { LicenseOnboarding } from '@/components/LicenseOnboarding';
import { REST_NS_V1 } from '../constants/legacyProtocol';

/* The tab strip has buttons of its own, so the submit button is taken by the
   attribute the styles already key off rather than by its wording. */
const activateButton = () =>
  document.querySelector('[data-onboarding-btn]') as HTMLButtonElement;

beforeEach(() => {
  (window as unknown as Record<string, unknown>).wposConfig = {
    restUrl: `http://localhost/wp-json/${REST_NS_V1}`,
    nonce: 'test-nonce',
  };
});

afterEach(() => {
  cleanup();
  sessionStorage.clear();
  delete (window as unknown as Record<string, unknown>).wposConfig;
});

describe('the license screen with an empty field', () => {
  it('says what is missing before anything is clicked', () => {
    render(<LicenseOnboarding />);

    expect(
      screen.getByText(/paste your license key/i),
      'the message slot is never blank on arrival',
    ).toBeTruthy();
  });

  it('answers the click instead of swallowing it', () => {
    render(<LicenseOnboarding />);

    const button = activateButton();
    expect(button.hasAttribute('disabled'), 'the click has to land to be answered').toBe(false);

    fireEvent.click(button);

    expect(screen.getByText('Paste your license key.')).toBeTruthy();
  });

  it('answers Enter in the empty field the same way', () => {
    render(<LicenseOnboarding />);

    fireEvent.keyDown(screen.getByPlaceholderText(/XXXX-XXXX/i), { key: 'Enter' });

    expect(screen.getByText('Paste your license key.')).toBeTruthy();
  });

  it('clears the refusal as soon as the user starts typing', () => {
    render(<LicenseOnboarding />);

    fireEvent.click(activateButton());
    expect(screen.getByText('Paste your license key.')).toBeTruthy();

    fireEvent.change(screen.getByPlaceholderText(/XXXX-XXXX/i), { target: { value: 'ABCD' } });

    expect(screen.queryByText('Paste your license key.'), 'a typed key is not an empty one').toBeNull();
  });
});

/**
 * Pins that a server message is shown as TEXT, never as markup.
 *
 * The bug this guards (Atif, QA: "why <h4> <p> etc html tags are showing"):
 * Elementor's kit refuses deletion by answering wp_die() with a whole HTML
 * dialog. Inside the migration's REST request that ends the request, and its
 * markup arrived here as the failure message — the licence screen printed
 * "<h4> Are you sure you want to delete your Site Settings?</h4> <p> By
 * removing…" verbatim, tags included.
 */
describe('a message that arrives as HTML', () => {
  const WP_DIE_HTML =
    '<h4>\n\tAre you sure you want to delete your Site Settings?</h4>\n\n<p>\n\tBy removing this template you will delete your entire Site Settings.</p>';

  it('shows the words and none of the tags', async () => {
    const { stripMarkup } = await import('@/components/LicenseOnboarding');

    const text = stripMarkup(WP_DIE_HTML).replace(/\s+/g, ' ').trim();

    expect(text.includes('<'), 'no tag survives into the message slot').toBe(false);
    expect(text).toBe(
      'Are you sure you want to delete your Site Settings? By removing this template you will delete your entire Site Settings.',
    );
  });

  it('keeps the two blocks apart instead of fusing them into one word', async () => {
    const { stripMarkup } = await import('@/components/LicenseOnboarding');

    expect(stripMarkup('<p>first</p><p>second</p>').replace(/\s+/g, ' ').trim()).toBe('first second');
  });

  it('drops a script body rather than reading it out', async () => {
    const { stripMarkup } = await import('@/components/LicenseOnboarding');

    expect(stripMarkup('before<script>alert(1)</script>after').replace(/\s+/g, ' ').trim())
      .toBe('before after');
  });

  it('puts back the entities WordPress escaped on the way out', async () => {
    const { stripMarkup } = await import('@/components/LicenseOnboarding');

    expect(stripMarkup('Site&nbsp;Settings &amp; Global Colors &quot;Kit&quot;'))
      .toBe('Site Settings & Global Colors "Kit"');
  });
});
