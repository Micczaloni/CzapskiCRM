/** Client helpers for Ankieta Techniczna cz.2 (port from WP). */

export function buildInsulationSummaries(form: HTMLFormElement) {
  const setArray = (name: string, values: string[]) => {
    form.querySelectorAll(`input[name="${name}[]"]`).forEach((el) => el.remove());
    for (const v of values) {
      const input = document.createElement('input');
      input.type = 'hidden';
      input.name = `${name}[]`;
      input.value = v;
      form.appendChild(input);
    }
  };

  const wall = (prefix: string, count: number, offset = 0) => {
    const arr: string[] = [];
    for (let i = 1; i <= count; i++) {
      const material =
        (form.querySelector(`input[name="${prefix}_material_${i}"]`) as HTMLInputElement)?.value ||
        '';
      const insulation =
        (form.querySelector(`input[name="${prefix}_insulation_${i}"]`) as HTMLInputElement)?.value ||
        '';
      const total =
        (form.querySelector(`input[name="${prefix}_total_${i}"]`) as HTMLInputElement)?.value || '';
      if (material || insulation || total) {
        arr.push(
          `${offset + i}. Materiał: ${material}, Ocieplenie: ${insulation}cm, Grubość całkowita: ${total}`
        );
      }
    }
    return arr;
  };

  setArray('UF_CRM_1764086835', [
    ...wall('external_wall', 4, 0),
    ...wall('external_wall2', 4, 4),
  ]);
  setArray('UF_CRM_1764086848', wall('internal_wall', 4));
  setArray('UF_CRM_1764086886', wall('ceiling', 4));
  setArray('UF_CRM_1764086895', wall('attic_ceiling', 4));
  setArray('UF_CRM_1764086920', wall('heated_roof', 4));

  const windows: string[] = [];
  for (let i = 1; i <= 15; i++) {
    const width = (form.querySelector(`input[name="window_width_${i}"]`) as HTMLInputElement)?.value || '';
    const height = (form.querySelector(`input[name="window_height_${i}"]`) as HTMLInputElement)?.value || '';
    const material =
      (form.querySelector(`input[name="window_material_${i}"]`) as HTMLInputElement)?.value || '';
    const direction =
      (form.querySelector(`input[name="window_direction_${i}"]`) as HTMLInputElement)?.value || '';
    if (width || height || material || direction) {
      windows.push(
        `OZ${i}. Szerokość: ${width}, Wysokość: ${height}, Materiał: ${material}, Strona świata: ${direction}`
      );
    }
  }
  setArray('UF_CRM_1764086949', windows);

  const doors: string[] = [];
  for (let i = 1; i <= 3; i++) {
    const width = (form.querySelector(`input[name="door_width_${i}"]`) as HTMLInputElement)?.value || '';
    const height = (form.querySelector(`input[name="door_height_${i}"]`) as HTMLInputElement)?.value || '';
    const material =
      (form.querySelector(`input[name="door_material_${i}"]`) as HTMLInputElement)?.value || '';
    const direction =
      (form.querySelector(`input[name="door_direction_${i}"]`) as HTMLInputElement)?.value || '';
    if (width || height || material || direction) {
      doors.push(
        `D${i}. Szerokość: ${width}, Wysokość: ${height}, Materiał: ${material}, Strona świata: ${direction}`
      );
    }
  }
  const gw = (form.querySelector('input[name="garage_door_width"]') as HTMLInputElement)?.value || '';
  const gh = (form.querySelector('input[name="garage_door_height"]') as HTMLInputElement)?.value || '';
  const gm = (form.querySelector('input[name="garage_door_material"]') as HTMLInputElement)?.value || '';
  const gd = (form.querySelector('input[name="garage_door_direction"]') as HTMLInputElement)?.value || '';
  if (gw || gh || gm || gd) {
    doors.push(`BR. Szerokość: ${gw}, Wysokość: ${gh}, Materiał: ${gm}, Strona świata: ${gd}`);
  }
  setArray('UF_CRM_1764086954', doors);
}

export function fillAnkietaFormFromDeal(form: HTMLFormElement, deal: Record<string, unknown>) {
  const elements = form.querySelectorAll<HTMLInputElement | HTMLTextAreaElement | HTMLSelectElement>(
    'input[name], select[name], textarea[name]'
  );
  elements.forEach((el) => {
    const fieldName = el.name;
    if (!fieldName || fieldName === 'deal_id') return;
    const base = fieldName.endsWith('[]') ? fieldName.slice(0, -2) : fieldName;
    if (!(base in deal)) return;
    const value = deal[base];
    if (el instanceof HTMLInputElement && el.type === 'checkbox') {
      if (Array.isArray(value)) el.checked = value.map(String).includes(String(el.value));
      else el.checked = String(value) === String(el.value) || value === true || value === 1 || value === '1';
    } else if (el instanceof HTMLInputElement && el.type === 'radio') {
      el.checked = String(value) === String(el.value);
    } else if (Array.isArray(value)) {
      el.value = value.join(', ');
    } else if (value != null) {
      el.value = String(value);
    }
  });

  // Restore wall tables from summary strings
  const restoreWall = (
    field: string,
    apply: (idx: number, material: string, insulation: string, total: string) => void
  ) => {
    const raw = deal[field];
    if (!raw) return;
    const arr = Array.isArray(raw) ? raw : [raw];
    for (const item of arr) {
      const m = String(item).match(
        /^(\d+)\.\s*Materiał:\s*(.*?),\s*Ocieplenie:\s*(.*?)cm,\s*Grubość całkowita:\s*(.*)$/
      );
      if (!m) continue;
      const idx = m[1];
      const material = m[2];
      const insulation = m[3];
      const total = m[4];
      if (idx === undefined || material === undefined || insulation === undefined || total === undefined) continue;
      apply(parseInt(idx, 10), material.trim(), insulation.trim(), total.trim());
    }
  };

  restoreWall('UF_CRM_1764086835', (rawIdx, material, insulation, total) => {
    let table = 1;
    let idx = rawIdx;
    if (rawIdx > 4) {
      table = 2;
      idx = rawIdx - 4;
    }
    const p = table === 1 ? 'external_wall' : 'external_wall2';
    const mat = form.querySelector(`input[name="${p}_material_${idx}"]`) as HTMLInputElement | null;
    const ins = form.querySelector(`input[name="${p}_insulation_${idx}"]`) as HTMLInputElement | null;
    const tot = form.querySelector(`input[name="${p}_total_${idx}"]`) as HTMLInputElement | null;
    if (mat) mat.value = material;
    if (ins) ins.value = insulation;
    if (tot) tot.value = total;
  });

  const simpleWall = (field: string, prefix: string) =>
    restoreWall(field, (idx, material, insulation, total) => {
      const mat = form.querySelector(`input[name="${prefix}_material_${idx}"]`) as HTMLInputElement | null;
      const ins = form.querySelector(`input[name="${prefix}_insulation_${idx}"]`) as HTMLInputElement | null;
      const tot = form.querySelector(`input[name="${prefix}_total_${idx}"]`) as HTMLInputElement | null;
      if (mat) mat.value = material;
      if (ins) ins.value = insulation;
      if (tot) tot.value = total;
    });

  simpleWall('UF_CRM_1764086848', 'internal_wall');
  simpleWall('UF_CRM_1764086886', 'ceiling');
  simpleWall('UF_CRM_1764086895', 'attic_ceiling');
  simpleWall('UF_CRM_1764086920', 'heated_roof');

  const windows = deal.UF_CRM_1764086949;
  if (windows) {
    const arr = Array.isArray(windows) ? windows : [windows];
    for (const item of arr) {
      const m = String(item).match(
        /^OZ(\d+)\.\s*Szerokość:\s*(.*?),\s*Wysokość:\s*(.*?),\s*Materiał:\s*(.*?),\s*Strona świata:\s*(.*)$/
      );
      if (!m) continue;
      const idxRaw = m[1];
      const w = m[2];
      const h = m[3];
      const mat = m[4];
      const dir = m[5];
      if (idxRaw === undefined || w === undefined || h === undefined || mat === undefined || dir === undefined) continue;
      const idx = parseInt(idxRaw, 10);
      const set = (n: string, v: string) => {
        const el = form.querySelector(`input[name="${n}_${idx}"]`) as HTMLInputElement | null;
        if (el) el.value = v;
      };
      set('window_width', w.trim());
      set('window_height', h.trim());
      set('window_material', mat.trim());
      set('window_direction', dir.trim());
    }
  }
}

export function formToPayload(form: HTMLFormElement): Record<string, unknown> {
  buildInsulationSummaries(form);
  const fd = new FormData(form);
  const body: Record<string, unknown> = {};
  const arrays = new Map<string, string[]>();
  fd.forEach((v, k) => {
    if (k === 'deal_id') return;
    const key = k.endsWith('[]') ? k.slice(0, -2) : k;
    if (k.endsWith('[]')) {
      const list = arrays.get(key) ?? [];
      list.push(String(v));
      arrays.set(key, list);
    } else if (body[key] !== undefined) {
      const prev = body[key];
      body[key] = Array.isArray(prev) ? [...prev, String(v)] : [String(prev), String(v)];
    } else {
      body[key] = String(v);
    }
  });
  // also collect checked checkboxes with [] that FormData includes
  for (const [k, vals] of arrays) body[k] = vals;
  return body;
}
