# UI components

Every screen is built from a small set of reusable Twig components. Each component is one file with one set of options, so a button, search box or table looks and behaves the same in every portal.

## Component list

| Component | What it does |
| --- | --- |
| **Button** | Primary, secondary, danger and link styles, with a loading state while a request runs |
| **Search** | A box that filters as you type, with a short delay, and keeps the query in the URL |
| **Table** | Sortable columns, paging, an empty state and a row action menu, loaded in place |
| **Form fields** | Field, select, date, phone and amount inputs with inline errors |
| **Feedback** | Toasts, confirm dialogs, badges and a skeleton loader |
| **Icon** | `components/icon.twig`: line icons on a 24 px grid (shapes follow Lucide, ISC licence), kept in the repo so there is no icon font or CDN |
| **Stat tile and card** | `stat.twig` takes an `icon` and a `tone`; `card.twig` takes an `icon`, a `count` beside the title and an `actions` block for links on the right |
| **Public site parts** | The school's public page has its own small set in `resources/views/public/`, styled by the `.ps-*` classes and the school colour `--sc`: `_button.twig` (primary, secondary, light, outline-light), `_section_head.twig`, `_gallery.twig` (the framed carousel), `_course_card.twig`, `_branch_card.twig`, `_stat_strip.twig`, `_steps.twig`, `_requirements.twig`, `_page_hero.twig` and `_cta_band.twig`. See [Look and layout](16-public-school-page.md#look-and-layout). |

Further components the screens will need (Proposed): stat tile (dashboard numbers), money (formatted KES with the overdue colour rule), status badge (lesson, enrolment and payment states), empty state, page header with actions, tabs, and a modal shell.

## File layout (Proposed)

```
resources/views/
  layouts/        one base layout per portal (platform, owner, branch, instructor, learner, public)
  components/     button.twig, search.twig, table.twig, field.twig, select.twig, date.twig,
                  phone.twig, amount.twig, toast.twig, confirm.twig, badge.twig,
                  skeleton.twig, stat.twig, money.twig, empty.twig
  pages/          full pages, grouped by portal
  partials/       HTMX fragments returned on their own (table bodies, dashboard blocks)
  errors/         403, 404, 419, 429, 500, 503
```

Components are called with Twig `include` or `embed` and an options hash, for example:

```twig
{% include 'components/button.twig' with {
    label: 'Record payment',
    style: 'primary',
    hx_post: path('payments.store', { learner: learner.id }),
    hx_target: '#payments'
} %}
```

Rules for components:

- One file per component, options documented in a comment at the top of the file.
- No database calls or business rules inside a template. Controllers pass ready-to-show data.
- Every interactive component has a visible focus state and a tap target of at least 44 px.
- Components use the brand tokens (see [Brand and theme](#brand-and-theme)), never raw hex values.
- Tailwind classes live in the component, not in pages. A page that needs a new look gets a new option on the component.

## App shell

The school and platform portals share `layouts/app.twig`; `layouts/school.twig` and `layouts/platform.twig` only supply the menu, the brand and the banners.

- **Side menu:** fixed to the left at full height in `asphalt-900`, with its own scroll. Each link has an icon, links sit under short group headings (Daily work, Money and messages, School, Insight, Admin; for the platform, Schools and money, Team, System), and the current page is filled `brand-600` with `aria-current="page"`. Links and whole groups are left out when the user lacks the permission, so a clerk never sees an empty Admin heading.
- **Toggle:** one button in the top bar. On screens 1024 px and wider it shrinks the menu to icons only (labels stay for screen readers and show as a tooltip). The choice is kept in the `dd_nav` cookie, which the server reads, so the page is drawn the right way on the first paint with no flicker. On phones the same button opens the menu as a drawer over a dimmed page; the dimmed area, the close button, Escape and choosing a link close it, and the page behind is made inert while it is open.
- **Top bar:** white, sticky, with the toggle, the date and the account menu (name, Change password, Log out). On phones it also shows the school name.
- **Script:** `public/assets/js/app.js`, no inline script, because the Content-Security-Policy allows none. The states are `data-nav="collapsed"` and `data-nav-open` on `#app-shell`, styled with the `nav-collapsed:` and `nav-open:` variants defined in `resources/css/app.css`.

To add a page to the menu, add an item with `key`, `label`, `icon`, `href` and `show` (its permission check) to the right group in the portal layout, and set `nav` to the same key in the page.

## HTMX patterns

DerevaDesk uses HTMX so that forms, search, filters and paging swap only the part of the page that changed.

| Need | Pattern |
| --- | --- |
| Search as you type | `hx-get` on the input, `hx-trigger="input changed delay:300ms"`, `hx-target` the table body, `hx-push-url="true"` |
| Filters and paging | Links and selects with `hx-get` and `hx-push-url="true"`, so back, refresh and shared links show the same list |
| Forms | `hx-post` to the same route a normal form would use; on validation errors return the form fragment with inline errors and status 422 |
| Row actions | `hx-post` or `hx-delete` with `hx-confirm` for anything destructive, swapping only the row |
| Dashboard blocks | Each block loads with `hx-get` and `hx-trigger="load"`, showing a skeleton first |
| Redirect after success | Server sends `HX-Redirect` or `HX-Location`; toast message passed with `HX-Trigger` |

Server rules:

- A controller checks the `HX-Request` header. With it, it returns only the fragment; without it, it returns the full page. Every URL works both ways, so a refresh never breaks.
- The CSRF token is in a `<meta>` tag and sent on every HTMX request with `hx-headers` on `<body>`. Plain forms carry it as a hidden field.
- An expired session on an HTMX request returns `HX-Redirect` to the login page instead of a login fragment inside a table.
- HTMX is vendored as one pinned file under `public/assets`, not loaded from a CDN.

## Error pages

Error pages use `{{ app.name }}` and the support contacts from `.env` (see [Configurable names](07-architecture.md#configurable-names)), never a hard-coded product name.

Error pages for 403, 404, 419 (expired form), 429 (too many requests), 500 and 503 (maintenance) share one layout. Each gives a plain sentence, a way back, and a reference code that matches the log. HTMX requests get the same message as a toast instead of a broken page.

| Code | When | Message idea |
| --- | --- | --- |
| 403 | The user lacks the permission | "You don't have access to this page." |
| 404 | No such page or record in this school | "We couldn't find that page." |
| 419 | CSRF token expired | "This form expired. Reload the page and try again." |
| 429 | Rate limit hit | "Too many tries. Wait a minute and try again." |
| 500 | Unhandled error | "Something went wrong on our side." plus the reference code |
| 503 | Maintenance mode | "{{ app.name }} is being updated and will be back shortly." |

The reference code is a short random ID written to the Monolog context of the same request, so support can find the log line from a screenshot. HTMX does not swap 4xx and 5xx responses by default; a small script listens for `htmx:responseError` and shows the server's message as a toast.

## Styling

- Tailwind built with its CLI into one CSS file, plus a small custom CSS file for what Tailwind does not cover.
- The Tailwind content paths include `resources/views/**/*.twig`, so unused classes are dropped from the build.
- Colours follow the money rule: red only for overdue balances and errors, so red always means "act on this".
- Pages and components use the semantic tokens below (`bg-brand-600`, `text-danger-700`), never raw hex values or Tailwind's default palette names, so the theme can change in one file.

## Brand and theme

**Road blue and lane yellow.** Confirmed as the final brand on 16 Dec 2026. A deep blue for trust and money screens, a road-marking yellow for highlights, and dark asphalt grey for structure. Red stays reserved for overdue balances and errors, and green only means paid or done. The brand avoids M-Pesa's green so the app never looks like Safaricom's own product.

Every text pairing below was checked against WCAG 2.1 contrast and meets AA (4.5:1) or better, because many users will read on cheap Android screens, often outdoors.

### Palette

| Role | Token | Hex | Use | Contrast |
| --- | --- | --- | --- | --- |
| Primary | `brand-600` | `#1F52CC` | Primary buttons, links, active menu item, focus ring | 6.7:1 on white; white text on it 6.7:1 |
| Primary dark | `brand-700` | `#1A42A6` | Button hover and pressed, headings on tinted panels | 8.9:1 with white |
| Primary tint | `brand-50` | `#EFF5FF` | Selected rows, info panels | `brand-700` text on it 8.1:1 |
| Secondary | `asphalt-800` / `asphalt-900` | `#1E293B` / `#0F172A` | Side menu (900), instructor header (800); the top bar is white | white text on them 14.6:1 and up; `asphalt-300` menu text on 900 is 12.0:1 |
| Accent | `lane-400` | `#F5B800` | Highlights, "Trial" and "L" badges, today marker in the diary; always with dark text | `#0F172A` text on it 10.0:1 |
| Accent text | `lane-700` | `#8A6300` | Accent-coloured text on white | 5.4:1 |
| Success | `success-700` / `success-100` | `#15803D` / `#DCFCE7` | Paid, lesson done, compliant | 5.0:1 on white; `#166534` on tint 6.5:1 |
| Warning | `warning-700` / `warning-100` | `#B45309` / `#FEF3C7` | Due soon, expiring in 30 days, lesson missed | 5.0:1 on white; `#92400E` on tint 6.4:1 |
| Danger | `danger-700` / `danger-100` | `#B91C1C` / `#FEE2E2` | Overdue balance, errors, delete | 6.5:1 on white; `#991B1B` on tint 6.8:1 |
| Info | `info-700` | `#0369A1` | Booked lessons, neutral notices | 5.9:1 on white |
| Text | `asphalt-900` | `#0F172A` | Body text | 17.1:1 on `#F8FAFC` |
| Muted text | `asphalt-600` | `#475569` | Secondary text, labels | 7.6:1 on white |
| Hint text | `asphalt-500` | `#64748B` | Placeholders and hints only, 14 px or larger | 4.8:1 on white |
| Borders | `asphalt-200` | `#E2E8F0` | Table lines, card borders | not for text |
| Page background | `asphalt-50` | `#F8FAFC` | App background behind white cards | not for text |

Full scales (for hovers, tints and charts):

| Scale | 50 | 100 | 200 | 300 | 400 | 500 | 600 | 700 | 800 | 900 | 950 |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| brand | `#EFF5FF` | `#DCE8FD` | `#B9D1FB` | `#8BB2F7` | `#5A8CF0` | `#3369E6` | `#1F52CC` | `#1A42A6` | `#1B3984` | `#1B3168` | `#111F45` |
| lane | `#FFFBEA` | `#FFF4CC` | `#FFE68A` | `#FFD447` | `#F5B800` | `#DB9F00` | `#B07F00` | `#8A6300` | `#6E4F06` | `#5C420B` | `#352500` |
| asphalt | `#F8FAFC` | `#F1F5F9` | `#E2E8F0` | `#CBD5E1` | `#94A3B8` | `#64748B` | `#475569` | `#334155` | `#1E293B` | `#0F172A` | `#020617` |

### Status colours

| Thing | Colour |
| --- | --- |
| Balance paid up | success |
| Balance due within 7 days | warning |
| Balance overdue | danger (the only place a balance is red) |
| Lesson booked / done / missed / cancelled | info / success / warning / asphalt |
| Expiry in 30 days / 7 days / passed | warning / danger / danger with "Expired" badge |
| School on trial | lane accent badge |

### Tailwind tokens

Tailwind v4 (the current standalone CLI) reads the theme from CSS in `resources/css/app.css`:

```css
@import "tailwindcss";

@theme {
  --color-brand-50: #EFF5FF;  --color-brand-100: #DCE8FD; --color-brand-200: #B9D1FB;
  --color-brand-300: #8BB2F7; --color-brand-400: #5A8CF0; --color-brand-500: #3369E6;
  --color-brand-600: #1F52CC; --color-brand-700: #1A42A6; --color-brand-800: #1B3984;
  --color-brand-900: #1B3168; --color-brand-950: #111F45;

  --color-lane-50: #FFFBEA;  --color-lane-100: #FFF4CC; --color-lane-200: #FFE68A;
  --color-lane-300: #FFD447; --color-lane-400: #F5B800; --color-lane-500: #DB9F00;
  --color-lane-600: #B07F00; --color-lane-700: #8A6300; --color-lane-800: #6E4F06;
  --color-lane-900: #5C420B; --color-lane-950: #352500;

  --color-asphalt-50: #F8FAFC;  --color-asphalt-100: #F1F5F9; --color-asphalt-200: #E2E8F0;
  --color-asphalt-300: #CBD5E1; --color-asphalt-400: #94A3B8; --color-asphalt-500: #64748B;
  --color-asphalt-600: #475569; --color-asphalt-700: #334155; --color-asphalt-800: #1E293B;
  --color-asphalt-900: #0F172A; --color-asphalt-950: #020617;

  --color-success-100: #DCFCE7; --color-success-700: #15803D; --color-success-800: #166534;
  --color-warning-100: #FEF3C7; --color-warning-700: #B45309; --color-warning-800: #92400E;
  --color-danger-100: #FEE2E2;  --color-danger-700: #B91C1C;  --color-danger-800: #991B1B;
  --color-info-100: #E0F2FE;    --color-info-700: #0369A1;

  --font-sans: system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans", Ubuntu, Arial, sans-serif;
  --font-mono: ui-monospace, "SFMono-Regular", Menlo, Consolas, "Liberation Mono", monospace;
  --radius-card: 0.75rem;
}
```

If the project pins Tailwind v3 instead, the same values go under `theme.extend.colors` and `fontFamily` in `tailwind.config.js`.

### Fonts

- **System font stack** (`--font-sans` above): Roboto on Android, Segoe UI on Windows, San Francisco on Apple. No web font download, so the first page is fast on slow data and cheap phones.
- Body text 16 px, line height 1.5; table text no smaller than 14 px; headings 600 weight, not larger than 24 px on phones.
- Money, plates, receipt numbers and times use `tabular-nums` so columns line up.
- A custom brand font (for example a self-hosted Inter subset) is a later option, only if it stays under 30 KB and does not slow the first page.

### Logo and name

- The wordmark is `{{ app.name }}` from `.env` in 600 weight, with a small road-lane icon (two yellow dashes on blue) as the app icon and favicon. Logo and icon paths come from `BRAND_LOGO_PATH` and `BRAND_ICON_PATH`.
- `<meta name="theme-color">` uses `BRAND_THEME_COLOR` (`#1F52CC`) so the Android browser bar matches.
- A school's own logo and name appear on its learner page, receipts and SMS; the platform brand stays in the footer.

### Light and dark

- **Light is the default** and the only theme in the MVP: it reads best in daylight on low-cost screens.
- Dark mode comes later (per the spec). When it does, it uses the same tokens mapped as follows, switched with a `dark` class on `<html>` and the user's choice saved:

| Token use | Light | Dark |
| --- | --- | --- |
| Page background | `asphalt-50` `#F8FAFC` | `asphalt-900` `#0F172A` |
| Card | white | `asphalt-800` `#1E293B` |
| Body text | `asphalt-900` | `asphalt-200` `#E2E8F0` (14.5:1) |
| Muted text | `asphalt-600` | `asphalt-400` `#94A3B8` (7.0:1) |
| Links | `brand-600` | `brand-400` `#5A8CF0` (5.5:1) |
| Primary button | `brand-600`, white text | `brand-600`, white text |
| Accent | `lane-400` with dark text | `lane-400` with dark text (8.2:1 against cards) |

### Accessibility rules

- Never use colour alone: every status badge has a word ("Overdue", "Done"), and every alert an icon.
- Focus ring: 2 px `brand-600` with a 2 px white offset, visible on every interactive element.
- Tap targets at least 44 by 44 px; spacing between row actions at least 8 px.
