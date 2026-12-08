/**
 * One muted line under the composer: AI output can be wrong. Single line with
 * an ellipsis so it never wraps or pushes the layout in the narrow panel or on
 * mobile; centred, so it reads the same in RTL. Colour is a low-contrast token
 * (light + dark follow the theme variables).
 */
import { useT } from '../../i18n/react';

/** The English line, as the catalog's `composer.disclaimer` carries it. */
export const CHAT_DISCLAIMER_TEXT = 'WPOS can make mistakes. Review changes before publishing.';

export function ChatDisclaimer() {
  const { t } = useT();
  return (
    <p
      data-testid="chat-disclaimer"
      style={{
        margin: '8px 0 0',
        padding: 0,
        width: '100%',
        textAlign: 'center',
        fontSize: 10.5,
        lineHeight: '14px',
        letterSpacing: '0.01em',
        fontWeight: 400,
        userSelect: 'none',
        color: 'var(--text-dim, #8a8a8a)',
        opacity: 0.6,
        whiteSpace: 'nowrap',
        overflow: 'hidden',
        textOverflow: 'ellipsis',
      }}
    >
      {t('composer.disclaimer')}
    </p>
  );
}
