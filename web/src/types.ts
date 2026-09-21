export type Role = 'handlowiec' | 'koordynator' | 'admin' | string;

export type User = {
  email: string;
  name: string;
  role: Role;
  role_label: string;
  is_admin: boolean;
  can_see_all: boolean;
};

export type Pipeline = {
  slug: string;
  label: string;
  shortLabel: string;
  kind: string;
  group: string;
  canCreate: boolean;
};

export type SessionGates = {
  must_change_password: boolean;
  rodo_consent_required: boolean;
  totp_required: boolean;
};

export type MeResponse = {
  ok: boolean;
  csrf?: string;
  user: User;
  unread: number;
  pipelines: Pipeline[];
  gates?: SessionGates;
};

export type DashboardTodo = {
  kind: string;
  dealId: number;
  label: string;
  href: string;
};

export type DashboardStats = {
  deals: number;
  ankieta: number;
  checklist: number;
  stale: number;
  www_unassigned?: number;
  www_new?: number;
  open_tasks?: number;
  next_overdue?: number;
};

export type DashboardTask = {
  id: number;
  deal_id: number;
  title: string;
  due_at?: string | null;
  deal_title?: string;
  href?: string;
  overdue?: boolean;
};

export type InstallJob = {
  title?: string;
  scheduled_at?: string;
  status?: string;
  deal_id?: number;
};

export type DashboardOps = {
  smtp: boolean;
  imap: boolean;
};

export type DashboardResponse = {
  ok: boolean;
  mode?: 'sales' | 'office' | string;
  stats: DashboardStats;
  todos: DashboardTodo[];
  tasks?: DashboardTask[];
  installs: InstallJob[];
  unread: number;
  featured: Pipeline[];
  ops?: DashboardOps | null;
};

export type DealCard = {
  id: number;
  title: string;
  stage_id: string | null;
  stage_label: string;
  opportunity: number | null;
  contact_id: number | null;
  partner_email: string | null;
  date_create: string | null;
  date_modify: string | null;
  client_name: string;
  phone: string | null;
  email: string | null;
  checklist_done: number;
  checklist_total: number;
    ankieta_pending: boolean;
  admin_note?: boolean;
  next_contact_at?: string | null;
};

export type DealsPageResponse = {
  ok: boolean;
  deals: DealCard[];
  total: number;
  hasMore: boolean;
  nextOffset: number;
  pipeline: { slug: string; label: string; kind: string; canCreate?: boolean };
  counts?: Record<string, number>;
  stageCounts?: Record<string, number>;
  seeAll?: boolean;
};

export type DealFile = {
  id: number;
  name?: string;
  original_name?: string;
  label?: string;
  downloadUrl?: string;
  kind?: string;
  mime_type?: string;
  thumb_url?: string;
};

export type EditableField = {
  name: string;
  label: string;
  type: string;
  value: string;
  placeholder?: string;
  options?: { value: string; label: string }[];
};

export type DealDetailResponse = {
  ok: boolean;
  deal: {
    id: number;
    title: string;
    stage_id: string;
    stage_label: string;
    partner_email: string;
    date_create?: string | null;
    date_modify?: string | null;
    comments: string | null;
    adminNote: string | null;
    uf: { label: string; value: string }[];
    pipeline?: string;
    install_jobs?: unknown[];
    offer_price?: string | null;
    offer_power?: string | null;
    offer_terms?: string | null;
    next_contact_at?: string | null;
    capture?: {
      kind?: string;
      source_url?: string;
      host?: string;
      path?: string;
      duplicate?: boolean;
      duplicate_ids?: number[];
      utm?: Record<string, string>;
      company_nip?: string;
      company_name?: string;
      company_industry?: string;
      referrer_name?: string;
      referrer_email?: string;
      www_converted_to?: string;
      www_origin_title?: string;
    };
  };
  contact: { id: number; name: string; phone: string | null; email: string | null } | null;
  editable: {
    contact: { id: number | null; name: string; phone: string; email: string };
    fields: EditableField[];
  };
  files: DealFile[];
};

export type ChecklistItem = {
  fieldId: string;
  label: string;
  checked: boolean;
  disabled?: boolean;
  isAnkieta?: boolean;
};

export type ChecklistStage = {
  n: number;
  label: string;
  unlocked: boolean;
  complete: boolean;
  items: ChecklistItem[];
};

export type DealComment = {
  id: number;
  date: string;
  text: string;
  fromSales: boolean;
  authorName?: string | null;
  authorEmail?: string | null;
  reply?: { id?: number; text: string; date: string; authorName?: string | null } | null;
  replyTo?: number | null;
};
