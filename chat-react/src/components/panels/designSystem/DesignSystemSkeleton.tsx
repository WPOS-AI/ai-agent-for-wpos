import { useT } from '../../../i18n/react';

/* The Design System while WordPress is being read: the shape of the Overview
   (title, four stat tiles, five rows) in the app's own skeleton pulse, instead of
   a line of "Reading…" text. */

const Bone = ({ className }: { className: string }) => <div className={`skeleton-bone ${className}`} aria-hidden="true" />;

export function DesignSystemSkeleton() {
  const { t } = useT();
  return (
    <div role="status" aria-busy="true" aria-label={t('designSystem.loading')}>
      <Bone className="h-[16px] w-[140px] rounded-[4px]" />
      <Bone className="h-[11px] w-[62%] rounded-[4px] mt-[8px]" />
      <div className="grid grid-cols-2 sm:grid-cols-4 gap-[10px] mt-[18px]">
        {[0, 1, 2, 3].map((i) => <Bone key={i} className="h-[53px] rounded-lg" />)}
      </div>
      <div className="flex flex-col gap-[14px] mt-[14px]">
        {[0, 1, 2, 3, 4].map((i) => <Bone key={i} className="h-12 rounded-lg" />)}
      </div>
    </div>
  );
}
