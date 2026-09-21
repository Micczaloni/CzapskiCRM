import {
  Children,
  isValidElement,
  useEffect,
  useId,
  useMemo,
  useRef,
  useState,
  type ChangeEvent,
  type ReactElement,
  type ReactNode,
  type SelectHTMLAttributes,
} from 'react';
import { createPortal } from 'react-dom';

type OptionItem = {
  value: string;
  label: string;
  disabled?: boolean;
};

function collectOptions(children: ReactNode): OptionItem[] {
  const out: OptionItem[] = [];
  Children.forEach(children, (child) => {
    if (!isValidElement(child)) return;
    if (child.type === 'option') {
      const props = child.props as { value?: string | number; disabled?: boolean; children?: ReactNode };
      const value = props.value != null ? String(props.value) : String(props.children ?? '');
      const label = typeof props.children === 'string' || typeof props.children === 'number'
        ? String(props.children)
        : value;
      out.push({ value, label, disabled: !!props.disabled });
      return;
    }
    if (child.type === 'optgroup') {
      const group = child as ReactElement<{ children?: ReactNode }>;
      out.push(...collectOptions(group.props.children));
    }
  });
  return out;
}

type SelectProps = Omit<SelectHTMLAttributes<HTMLSelectElement>, 'onChange'> & {
  onChange?: (e: ChangeEvent<HTMLSelectElement>) => void;
  children?: ReactNode;
};

export function Select({
  children,
  className,
  value,
  defaultValue,
  onChange,
  disabled,
  name,
  id,
  required,
  'aria-label': ariaLabel,
  ...rest
}: SelectProps) {
  const options = useMemo(() => collectOptions(children), [children]);
  const isControlled = value !== undefined;
  const [inner, setInner] = useState(() => String(defaultValue ?? options[0]?.value ?? ''));
  const current = isControlled ? String(value ?? '') : inner;
  const [open, setOpen] = useState(false);
  const [focusIdx, setFocusIdx] = useState(0);
  const wrapRef = useRef<HTMLDivElement>(null);
  const listRef = useRef<HTMLUListElement>(null);
  const listId = useId();
  const [listPos, setListPos] = useState<{ top: number; left: number; width: number } | null>(null);

  useEffect(() => {
    if (!isControlled && defaultValue !== undefined) setInner(String(defaultValue));
  }, [defaultValue, isControlled]);

  useEffect(() => {
    if (!open) return;
    const idx = Math.max(0, options.findIndex((o) => o.value === current));
    setFocusIdx(idx);
    const place = () => {
      const el = wrapRef.current;
      if (!el) return;
      const r = el.getBoundingClientRect();
      const maxH = 256;
      const spaceBelow = window.innerHeight - r.bottom - 8;
      const openUp = spaceBelow < 140 && r.top > spaceBelow;
      const top = openUp ? Math.max(8, r.top - Math.min(maxH, options.length * 40 + 16) - 4) : r.bottom + 4;
      setListPos({ top, left: r.left, width: r.width });
    };
    place();
    const onDoc = (e: MouseEvent) => {
      const t = e.target as Node;
      if (wrapRef.current?.contains(t) || listRef.current?.contains(t)) return;
      setOpen(false);
    };
    window.addEventListener('resize', place);
    window.addEventListener('scroll', place, true);
    document.addEventListener('mousedown', onDoc);
    return () => {
      window.removeEventListener('resize', place);
      window.removeEventListener('scroll', place, true);
      document.removeEventListener('mousedown', onDoc);
    };
  }, [open, options, current]);

  function emit(next: string) {
    if (!isControlled) setInner(next);
    if (onChange) {
      const synthetic = {
        target: { value: next, name: name || '' },
        currentTarget: { value: next, name: name || '' },
      } as ChangeEvent<HTMLSelectElement>;
      onChange(synthetic);
    }
  }

  function pick(opt: OptionItem) {
    if (opt.disabled) return;
    emit(opt.value);
    setOpen(false);
  }

  const selected = options.find((o) => o.value === current);
  const label = selected?.label ?? (current || '—');

  return (
    <div ref={wrapRef} className={`crm-select-wrap ${className || ''}`.trim()}>
      {name ? <input type="hidden" name={name} value={current} required={required} /> : null}
      <button
        type="button"
        id={id}
        className={`crm-select-trigger ${disabled ? 'crm-select-trigger--disabled' : ''}`.trim()}
        disabled={disabled}
        aria-haspopup="listbox"
        aria-expanded={open}
        aria-controls={listId}
        aria-label={ariaLabel}
        aria-required={required}
        onClick={() => {
          if (!disabled) setOpen((v) => !v);
        }}
        onKeyDown={(e) => {
          if (disabled) return;
          if (e.key === 'ArrowDown' || e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            setOpen(true);
          }
        }}
        {...(rest as object)}
      >
        <span className={`crm-select-label ${selected ? '' : 'crm-select-placeholder'}`.trim()}>{label}</span>
        <svg className="crm-select-arrow" width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true">
          <path d="M6 9l6 6 6-6" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round" />
        </svg>
      </button>
      {open && listPos
        ? createPortal(
            <ul
              ref={listRef}
              id={listId}
              role="listbox"
              className="crm-select-list"
              style={{
                position: 'fixed',
                top: listPos.top,
                left: listPos.left,
                width: listPos.width,
                zIndex: 10000,
              }}
              onKeyDown={(e) => {
                if (e.key === 'Escape') {
                  setOpen(false);
                  return;
                }
                if (e.key === 'ArrowDown') {
                  e.preventDefault();
                  setFocusIdx((i) => Math.min(options.length - 1, i + 1));
                }
                if (e.key === 'ArrowUp') {
                  e.preventDefault();
                  setFocusIdx((i) => Math.max(0, i - 1));
                }
                if (e.key === 'Enter') {
                  e.preventDefault();
                  const opt = options[focusIdx];
                  if (opt) pick(opt);
                }
              }}
            >
              {options.map((opt, i) => {
                const selectedOpt = opt.value === current;
                return (
                  <li
                    key={`${opt.value}-${i}`}
                    role="option"
                    aria-selected={selectedOpt}
                    aria-disabled={opt.disabled || undefined}
                    className={[
                      'crm-select-option',
                      selectedOpt ? 'crm-select-option--selected' : '',
                      i === focusIdx ? 'crm-select-option--focused' : '',
                      opt.disabled ? 'crm-select-option--disabled' : '',
                    ]
                      .filter(Boolean)
                      .join(' ')}
                    onMouseEnter={() => setFocusIdx(i)}
                    onClick={() => pick(opt)}
                  >
                    <span className="crm-select-option-label">{opt.label}</span>
                    {selectedOpt ? (
                      <svg className="crm-select-check" width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                        <path d="M5 13l4 4L19 7" stroke="currentColor" strokeWidth="2.4" strokeLinecap="round" strokeLinejoin="round" />
                      </svg>
                    ) : null}
                  </li>
                );
              })}
            </ul>,
            document.body,
          )
        : null}
    </div>
  );
}
