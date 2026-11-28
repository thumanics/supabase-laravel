#!/usr/bin/env python3
"""Derive docker-compose.ghcr.yml from docker-compose.yml.

The two files describe the same pre-production stack; the GHCR variant pulls
the images published by the Deploy workflows (ghcr.io/<owner>/<repo>-api and
-web) instead of building them on the server. Run it again after any change of
docker-compose.yml:  python3 make-ghcr-compose.py
"""
import re
from pathlib import Path

here = Path(__file__).resolve().parent
source = (here / 'docker-compose.yml').read_text(encoding='utf-8').replace('\r\n', '\n')

API = "ghcr.io/${SL_IMAGE_REPOSITORY:-thumanics/supabase-laravel}-api:${SL_IMAGE_TAG:-latest}"
WEB = "ghcr.io/${SL_IMAGE_REPOSITORY:-thumanics/supabase-laravel}-web:${SL_IMAGE_TAG:-latest}"

out = source

# A service's `build:` block: the key and every line indented deeper than it.
out = re.sub(r"\n    build:\n(?:      .*\n|\n(?=      ))*", "\n", out)
out = out.replace("    image: sl-preprod-api:latest\n    pull_policy: never\n", f"    image: {API}\n")
out = out.replace("    image: sl-preprod-api:latest\n", f"    image: {API}\n    pull_policy: always\n")
out = out.replace("    image: sl-preprod-web:latest\n", f"    image: {WEB}\n    pull_policy: always\n")

assert 'build:' not in out, 'a build section is left'
assert 'sl-preprod-api:latest' not in out and 'sl-preprod-web:latest' not in out, 'a local image is left'

header = """# GENERATED from docker-compose.yml by make-ghcr-compose.py: edit that file,
# then run `python3 make-ghcr-compose.py`.
#
# The same pre-production stack, with the images the Deploy workflows publish
# on GHCR instead of building them on the server (a build took the single CPU
# for minutes and slowed everything on it). In Dokploy: source Git, Compose
# Path ./apps/api/production/preprod/docker-compose.ghcr.yml, and the registry
# ghcr.io declared (Dokploy > Registry, a GitHub token with read:packages: the
# packages of a private repository are private). Variables:
#   SL_IMAGE_TAG         latest (default), main, or sha-<full commit> to pin
#   SL_IMAGE_REPOSITORY  thumanics/supabase-laravel (default)
# The mounted scripts (initdb, dba.sql, the edge router) still come from the
# repository checkout, which is why the source stays Git and not Raw.
#
"""
(here / 'docker-compose.ghcr.yml').write_text(header + out, encoding='utf-8', newline='\n')
print('docker-compose.ghcr.yml written')
