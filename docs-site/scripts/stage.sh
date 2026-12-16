#!/bin/sh
# Stage the homepage at / and the docs build at /docs/.
set -e
cd "$(dirname "$0")/.."
rm -rf .deploy
mkdir -p .deploy/docs
cp -r ../site/public/. .deploy/
cp -r dist/. .deploy/docs/
# Workers reads only the root _headers. The homepage CSP must not apply to the docs.
{
  cat .deploy/_headers
  printf '\n# Docs\n/docs/*\n  ! Content-Security-Policy\n'
  sed 's#^/_astro/\*#/docs/_astro/*#' .deploy/docs/_headers
} > .deploy/_headers.new
mv .deploy/_headers.new .deploy/_headers
rm .deploy/docs/_headers
# Agents read /.well-known/ at the origin. The docs build writes it under /docs/.
if [ -d .deploy/docs/.well-known ]; then
  mkdir -p .deploy/.well-known
  cp -r .deploy/docs/.well-known/. .deploy/.well-known/
fi
cp public/t.js .deploy/t.js
{
  printf '/docs/guides/decisions /docs/system-one/clef/ 301\n'
  printf '/docs/guides/decisions/ /docs/system-one/clef/ 301\n'
} > .deploy/_redirects
# page-view script on the homepage and every docs page
find .deploy -name '*.html' -exec sed -i 's#</body>#<script src="/t.js" defer></script></body>#' {} +
