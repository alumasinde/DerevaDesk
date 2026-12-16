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
- Tailwind classes live in the component, not in pages. A page that needs a new look gets a new option on the component.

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

Error pages for 403, 404, 419 (expired form), 429 (too many requests), 500 and 503 (maintenance) share one layout. Each gives a plain sentence, a way back, and a reference code that matches the log. HTMX requests get the same message as a toast instead of a broken page.

| Code | When | Message idea |
| --- | --- | --- |
| 403 | The user lacks the permission | "You don't have access to this page." |
| 404 | No such page or record in this school | "We couldn't find that page." |
| 419 | CSRF token expired | "This form expired. Reload the page and try again." |
| 429 | Rate limit hit | "Too many tries. Wait a minute and try again." |
| 500 | Unhandled error | "Something went wrong on our side." plus the reference code |
| 503 | Maintenance mode | "DerevaDesk is being updated and will be back shortly." |

The reference code is a short random ID written to the Monolog context of the same request, so support can find the log line from a screenshot. HTMX does not swap 4xx and 5xx responses by default; a small script listens for `htmx:responseError` and shows the server's message as a toast.

## Styling

- Tailwind built with its CLI into one CSS file, plus a small custom CSS file for what Tailwind does not cover.
- The Tailwind content paths include `resources/views/**/*.twig`, so unused classes are dropped from the build.
- Colours follow the money rule: red only for overdue balances and errors, so red always means "act on this".
