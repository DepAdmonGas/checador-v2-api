#!/bin/bash
set -euo pipefail

for unit in checador-journey-prod.service checador-journey-prod.timer; do
  systemctl show "$unit" -p LoadState -p ActiveState -p UnitFileState
done

timer_state="$(systemctl show checador-journey-prod.timer -p UnitFileState --value)"
timer_active="$(systemctl show checador-journey-prod.timer -p ActiveState --value)"
service_active="$(systemctl show checador-journey-prod.service -p ActiveState --value)"
if [[ "$timer_state" == enabled || "$timer_active" == active || "$service_active" == active ]]; then
  echo "PRODUCTION_JOURNEY_NOT_DISABLED" >&2
  exit 2
fi
echo "PRODUCTION_JOURNEY_DISABLED=YES"
