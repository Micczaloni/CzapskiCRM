# CzapskiCRM — Redesign v2 (information architecture)

Branch: `redesign-v2` · Backup remains on `main` @ `06867c2`

## Entities (existing)

| Entity | Role |
|--------|------|
| Lead / Deal | Opportunity in a pipeline (Consulting, Workshops, …) |
| Contact | Person; 360° across deals |
| Pipeline / Stage | Funnel columns (NEW → … → WON/LOSE) |
| Task / Timeline | Follow-ups, calls, next contact |
| Notification | Activity inbox |
| User / Role | Sales, coordinator (`can_see_all`), admin |
| Form / Public lead | Website capture → inbox |

## Workflow

`Inbound / New lead → Inbox → Qualify & assign → Contact → Offer (stage) → Won/Lost`  
Kanban = visual stage board. Calendar = task due dates.

## Classification

### KEEP
Leads inbox, deal card/drawer, contacts 360°, kanban, create-lead forms, notifications, calendar, analytics/export, roles/permissions, RODO/admin tools, global search.

### IMPROVE
Dashboard (command center), navigation IA, topbar (search + quick create), list/detail hierarchy, visual system, focus on 1–2 click paths for daily work.

### REMOVE / DEMOTE (routes stay; not in primary nav)
Energy leftovers in primary sales nav: installation map, power commissions, montages as first-class sales items. Legacy “Raport” stub. Duplicate entry points to the same list.

### ADD (this redesign wave)
- New IA + premium visual system (not a recolor)
- Quick Create menu (`+`)
- Attention-first Dashboard
- Slimmer topbar; denser, calmer shell
- Clear “Workspace / Insights / Admin” grouping

## New navigation

**Daily:** Home · Inbox · Pipeline · People · Calendar  
**Insights:** Analytics · Forecast  
**Create:** Quick Create → Lead / Contact path / Task (calendar)  
**Office** (coord+): Assignment, Embed, Import, Templates, Merge  
**Admin:** Users, Goals, Audit, Security, GDPR, Backup, Logs, Webhooks  

## Function map (existing → new place)

| Existing | New location |
|----------|--------------|
| Dashboard `/` | Home / command center |
| Leads `/deals/:slug` | Daily → Skrzynka leadów |
| Kanban `/kanban` | Daily → Pipeline |
| Contacts `/contacts` | Daily → Ludzie |
| Calendar `/kalendarz` | Daily → Kalendarz |
| Notifications | Daily → Aktywność (+ topbar bell) |
| Analytics / Forecast | More → Wyniki |
| New lead / Export / Mail / Map | More → Warsztat |
| Office tools | More → Biuro (coord+) |
| Admin tools | Admin section |
| Create flow | Topbar **Utwórz** (+ Ctrl/Cmd+Shift+C) |
| Global search | Topbar (unchanged API) |

Routes and PHP business logic unchanged — UI/IA only in this wave.

