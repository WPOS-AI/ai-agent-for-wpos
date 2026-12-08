import * as React from 'react';
import { ExternalLink, Image } from 'lucide-react';
import { useChat } from '../../context/ChatContext';
import { useT } from '../../i18n/react';
import { moodboardColors, moodboardFonts, moodboardImages, moodboardNotes } from '../../utils/moodboard';
import { BrandImage, Divider, EmptyPage, Label, PageHeader } from './designSystem/shared';

/** The moodboard behind this site's design: what the agent collected with the
 *  design-research tools. Rendered as a page of the Design System, in its design
 *  system (Geist, the grey ramp, small-caps section labels, mono captions). */
export function MoodboardPanel() {
  const { moodboard } = useChat();
  const { t } = useT();

  const colors = React.useMemo(() => moodboardColors(moodboard), [moodboard]);
  const fonts = React.useMemo(() => moodboardFonts(moodboard), [moodboard]);
  const allImages = React.useMemo(() => moodboardImages(moodboard), [moodboard]);
  /* An entry with nothing to show or link (a brand asset pointing at a
     manifest, say) is still direction — list its caption with the notes. */
  const images = React.useMemo(() => allImages.filter((img) => img.src || img.href), [allImages]);
  const notes = React.useMemo(() => [
    ...moodboardNotes(moodboard),
    ...allImages
      .filter((img) => !img.src && !img.href && img.caption)
      .map((img) => ({ id: img.id, text: img.caption as string, category: img.kind.replace(/_/g, ' ') })),
  ], [moodboard, allImages]);

  if (!moodboard) {
    return (
      <EmptyPage header={<PageHeader title={t('panels.moodboard.title')} subtitle={t('designSystem.moodboard.subtitle')} />}
          icon={<Image size={28} />}
          title={t('panels.moodboard.empty')}
          hint={t('panels.moodboard.emptyHint')}
        />
    );
  }

  const { tone, industry, name } = moodboard;
  const sections: React.ReactNode[] = [];

  if (images.length > 0) {
    sections.push(
      <section key="references">
        <Label strong aside={t('designSystem.moodboard.referenceCount', { count: images.length })}>{t('panels.moodboard.references')}</Label>
        <div className="grid grid-cols-1 sm:grid-cols-2 gap-x-[14px] gap-y-[13px]">
          {images.map((img) => (
            <figure key={img.id} className="m-0 flex flex-col min-w-0">
              <div className="h-[106px] rounded-[10px] border border-[var(--sidebar-border)] bg-[var(--bg-elevated)] overflow-hidden">
                {img.src ? (
                  <BrandImage
                    src={img.src}
                    alt={img.caption || ''}
                    className="w-full h-full object-cover object-top"
                    fallback={<div className="w-full h-full flex items-center justify-center"><Image size={22} className="text-[var(--G0-DM)]" /></div>}
                  />
                ) : (
                  <div className="w-full h-full flex items-center justify-center">
                    <Image size={22} className="text-[var(--G0-DM)]" />
                  </div>
                )}
              </div>
              {img.href && (
                <a
                  href={img.href}
                  target="_blank"
                  rel="noopener noreferrer"
                  className="bk-mono mt-[6px] flex items-center gap-1 text-[7.5px] leading-[10px] text-[var(--G1-DM)] hover:text-[var(--G3-DM)] truncate"
                >
                  <ExternalLink size={8} className="shrink-0" />
                  <span className="truncate">{img.href.replace(/^https?:\/\/(www\.)?/i, '').replace(/\/$/, '')}</span>
                </a>
              )}
              {img.caption && (
                <figcaption className={`${img.href ? 'mt-[3px]' : 'mt-[6px]'} text-[9px] leading-3 text-[var(--G1-DM)] line-clamp-2`}>{img.caption}</figcaption>
              )}
            </figure>
          ))}
        </div>
      </section>,
    );
  }

  if (colors.length > 0) {
    sections.push(
      <section key="colors">
        <Label strong aside={t('designSystem.colors.count', { count: colors.length })}>{t('panels.moodboard.colors')}</Label>
        <div className="grid grid-cols-[repeat(auto-fill,minmax(72px,1fr))] gap-x-[10px] gap-y-[13px]">
          {colors.map((color) => (
            <div key={color.hex} className="flex flex-col min-w-0">
              <span className="block h-6 rounded-[5px] border border-[var(--sidebar-border)]" style={{ backgroundColor: color.hex }} aria-hidden="true" />
              <span className="bk-mono mt-[5px] block text-[7.5px] leading-[10px] uppercase text-[var(--G1-DM)] truncate">{color.hex}</span>
              {color.name && <span className="block text-[9px] leading-3 text-[var(--G1-DM)] truncate">{color.name}</span>}
            </div>
          ))}
        </div>
      </section>,
    );
  }

  if (fonts.length > 0) {
    sections.push(
      <section key="fonts">
        <Label strong aside={t('designSystem.type.styleCount', { count: fonts.length })}>{t('panels.moodboard.typography')}</Label>
        <div className="flex flex-col gap-[10px]">
          {fonts.map((font, i) => (
            <div key={i} className="rounded-[10px] border border-[var(--sidebar-border)] bg-[var(--bg-elevated)] px-3 py-[10px] min-w-0">
              <div
                className="text-[var(--G3-DM)] truncate"
                style={{ fontFamily: `"${font.fontFamily}", ui-sans-serif, system-ui, sans-serif`, fontSize: font.fontSize, fontWeight: font.fontWeight }}
              >
                {t('panels.moodboard.fontSample')}
              </div>
              <div className="bk-mono mt-1 text-[7.5px] leading-[10px] text-[var(--G0-DM)] truncate">{font.label}</div>
            </div>
          ))}
        </div>
      </section>,
    );
  }

  if (notes.length > 0) {
    sections.push(
      <section key="notes">
        <Label strong aside={t('designSystem.moodboard.noteCount', { count: notes.length })}>{t('panels.moodboard.notes')}</Label>
        <div className="rounded-lg border border-[var(--sidebar-border)] bg-[var(--bg-elevated)] px-3 py-[10px] flex flex-col gap-2">
          {notes.map((note) => (
            <div key={note.id} className="flex items-start gap-[7px] text-[10px] leading-[14px] text-[var(--G2-DM)]">
              <span className="w-[5px] h-[5px] mt-[5px] rounded-full bg-[var(--G0-DM)] shrink-0" aria-hidden="true" />
              <span className="min-w-0">
                {note.category && <span className="bk-mono text-[8px] text-[var(--G0-DM)]">{note.category} · </span>}
                {note.text}
              </span>
            </div>
          ))}
        </div>
      </section>,
    );
  }

  return (
    <>
      <PageHeader title={name || t('panels.moodboard.title')} subtitle={t('designSystem.moodboard.subtitle')} />
      {(tone || industry) && (
        <div className="flex flex-wrap items-center gap-[5px] -mt-[4px] mb-[14px]">
          {[tone, industry].filter(Boolean).map((label, i) => (
            <span key={i} className="h-[18px] px-[9px] inline-flex items-center rounded-full bg-[var(--row-active)] text-[8px] font-medium text-[var(--G2-DM)]">
              {label}
            </span>
          ))}
        </div>
      )}
      <div className="h-px bg-[var(--sidebar-border)] mb-[14px]" />
      {sections.map((node, i) => (
        <React.Fragment key={i}>
          {i > 0 && <Divider />}
          {node}
        </React.Fragment>
      ))}
    </>
  );
}
