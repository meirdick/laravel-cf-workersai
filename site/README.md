# laravel-cf-workersai site

The landing page. Static files. The docs Worker in `docs-site/` serves this page at `/` and the user docs at `/docs/`.

- `public/`: the landing page. Plain HTML and CSS. `app.js` is the copy button only.
- `docs-site/scripts/stage.sh` copies `public/` and `docs-site/dist` into `docs-site/.deploy/`.
- `npm run deploy` in `docs-site/` builds the docs, stages, and deploys the Worker `laravel-cf-workersai-docs`.

The public host is `https://laravel-cf-workersai.meirdick.com/`. The `workers.dev` host serves the same deploy.

Rules for the page:

- Every claim must be true for the released package. Check it against the README and the docs overview.
- No number that was not measured.
