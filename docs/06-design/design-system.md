# Design system

The interface uses the **Scholaris 3.0** designs exported from Lovable. `resources/css/app.css` is the Scholaris stylesheet
(tokens plus shell, panel, pill, table, KPI, notification and form classes). Its component classes are shared with later pages, so
future Scholaris screens can be ported without restyling.

> **Orbit alignment:** the whole interface was aligned to the `scholaris-orbit-react` design. The stylesheet is the same; the
> shared kit (`Avatar`, `EntityCell`, `CountUp`, `ProgressBar`, `Segmented`, `TabList`, `Switch`, status pills with a dot, password
> field with show/hide) mirrors Orbit's `features/scholaris/ui.jsx`, and charts use Recharts (`components/charts/`) styled as in Orbit.
> Use a switch for on/off preferences and a checkbox only for choosing items from a list. Orbit pages with no SMS counterpart
> (analytics, announcements, system health, grades, attendance) are intentionally not built.

> **Open item:** `scholaris-admin-style-guide.html` has not been supplied. Check the tokens against it when it is available.

## What is ported in Phase 1

| Scholaris design | SMS Phase 1 |
| --- | --- |
| Sidebar (`.shell-sidebar`, `.nav-item`), sticky top bar, appearance toggle | `components/navigation/app-shell.jsx`, `sidebar-nav.jsx` |
| Notification slide-over | `notification-menu.jsx` (empty state only: no notification source exists yet) |
| Profile area | `user-menu.jsx` (avatar, name, area switch, sign out) |
| Page heading, panels, KPI cards, pills | `page-header.jsx`, `placeholder-panel.jsx`, `placeholder-kpi.jsx`, `ui/badge.jsx` |
| Sign-in screen | `layouts/auth-layout.jsx` and the `pages/auth/*` pages |
| Dialog, dropdown, table, buttons, inputs | `components/ui/*` |

Scholaris features that need data (global search, KPI figures, the school, billing, users, support and analytics pages) are **not**
built. Their places show disabled controls or labelled placeholders, and they arrive in the phases that own them.

## Layouts

Platform, school and portal layouts all compose one `AppShell` and only differ by brand text and navigation. Scholaris only designs the
platform (super admin) console so far; the school and portal layouts reuse the same design language until Lovable designs for them exist.

## Behaviour

- Desktop: fixed 224px sidebar (200px below 1100px). Below 768px the sidebar slides in over an overlay.
- Dark mode: `dark` class, stored in `localStorage` (`sms-theme`), applied before first paint.
- Typeface: Inter. Radii 8/12/16px. Shadows `shadow-card`, `shadow-accent`.

## Adding designs that arrive later

When Lovable delivers new screens, port them into `resources/js/pages/<area>/` using the existing classes and `components/ui`, keep
stateful logic in Laravel, and add any new shared classes to `resources/css/app.css`.
