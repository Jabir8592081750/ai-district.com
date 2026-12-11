#!/usr/bin/env bash
# Auto-deploy AI District on the VPS: pull GitHub main every 2 minutes (root cron), like Hostinger Git deploy.
set -euo pipefail
APP=/home/aidistrict/htdocs/ai-district.com
export GIT_SSH_COMMAND="ssh -i /root/.ssh/aid_deploy -o IdentitiesOnly=yes -o StrictHostKeyChecking=accept-new"
cd "$APP"
git fetch -q origin main
if [[ "$(git rev-parse HEAD)" != "$(git rev-parse origin/main)" ]]; then
  git reset -q --hard origin/main
  chown -R aidistrict:aidistrict "$APP"
  logger -t aid-deploy "Deployed $(git rev-parse --short HEAD)"
fi
