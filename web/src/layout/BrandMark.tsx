import { useId } from 'react';

/** CzapskiCRM mark — ink/copper (design system v2) */
export function BrandMark({ className = '', title }: { className?: string; title?: string }) {
  const gid = useId().replace(/:/g, '');
  return (
    <span className={`side-logo-mark ${className}`.trim()} title={title ?? 'CzapskiCRM'} aria-hidden={title ? undefined : true}>
      <svg
        className="side-logo-mark-img"
        width={36}
        height={36}
        viewBox="0 0 36 36"
        xmlns="http://www.w3.org/2000/svg"
        aria-hidden="true"
      >
        <defs>
          <linearGradient id={`ccMark-${gid}`} x1="0" y1="0" x2="1" y2="1">
            <stop offset="0%" stopColor="#d97706" />
            <stop offset="100%" stopColor="#9a3412" />
          </linearGradient>
        </defs>
        <rect width="36" height="36" rx="10" fill={`url(#ccMark-${gid})`} />
        <text
          x="18"
          y="18"
          textAnchor="middle"
          dominantBaseline="central"
          fontFamily="Sora, Outfit, system-ui, sans-serif"
          fontSize="11.5"
          fontWeight="700"
          letterSpacing="0.02em"
          fill="#fff"
        >
          CC
        </text>
      </svg>
    </span>
  );
}
