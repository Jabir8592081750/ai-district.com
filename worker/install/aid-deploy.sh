#!/usr/bin/env bash
# Auto-deploy AI District on the VPS: pull GitHub main every 2 minutes (root cron), like Hostinger Git deploy.
# Also keeps the Outlook helper (/opt/aid-worker) and this script itself in step with the repository.
set -euo pipefail
APP=/home/aidistrict/htdocs/ai-district.com
WORKER=/opt/aid-worker
export GIT_SSH_COMMAND="ssh -i /root/.ssh/aid_deploy -o IdentitiesOnly=yes -o StrictHostKeyChecking=accept-new"
cd "$APP"
git fetch -q origin main
if [[ "$(git rev-parse HEAD)" != "$(git rev-parse origin/main)" ]]; then
  git reset -q --hard origin/main
  chown -R aidistrict:aidistrict "$APP"
  logger -t aid-deploy "Deployed $(git rev-parse --short HEAD)"
fi

# Self-update.
if ! cmp -s "$APP/worker/install/aid-deploy.sh" /usr/local/bin/aid-deploy; then
  install -m 755 "$APP/worker/install/aid-deploy.sh" /usr/local/bin/aid-deploy
  logger -t aid-deploy "Updated aid-deploy"
fi

# Outlook helper: copy new code and restart only when something changed. The browser profile
# (the Microsoft sign-in) and .env are never touched, so the session survives the restart.
if [[ -d "$WORKER" ]]; then
  OWNER=$(stat -c %U "$WORKER")
  CHANGED=$(rsync -rlt --delete --itemize-changes --exclude node_modules --exclude .env --exclude profile --exclude install --exclude test "$APP/worker/" "$WORKER/" | grep -E '^[<>ch*]' | grep -v '^\.' || true)
  if [[ -n "$CHANGED" ]]; then
    chown -R "$OWNER":"$OWNER" "$WORKER"
    if grep -q 'package' <<<"$CHANGED"; then
      sudo -u "$OWNER" bash -c "cd $WORKER && (npm ci --omit=dev || npm install --omit=dev)" >/dev/null 2>&1 || true
    fi
    systemctl restart aid-worker
    logger -t aid-deploy "Outlook helper updated and restarted"
  fi
fi
