#!/bin/bash

# Connectivity
# https://github.com/Devenet/Connectivity
#
#  Test connectivity and log results to a monthly CSV file
#
#  Must be called every 5 minutes
#    (CRON example: */5 * * * * /var/www/html/connectivity/check.sh)
#
#  Dependencies: bash, ping (iputils-ping), awk

# CONFIGURATION
LOG_DIR="/var/www/html/connectivity/logs"

# RUNTIME
LOG_FILE="$LOG_DIR/log_$(date '+%Y-%m').csv"
TIMESTAMP=$(date '+%Y-%m-%d %H:%M:%S')
TARGETS=("8.8.8.8" "1.1.1.1" "9.9.9.9")

success=0
total_latency=0
count=0

for target in "${TARGETS[@]}"; do
    result=$(ping -c 3 -W 2 "$target" 2>/dev/null)
    if [ $? -eq 0 ]; then
        success=$((success + 1))
        latency=$(echo "$result" | grep 'rtt' | awk -F'/' '{print $5}')
        if [ -n "$latency" ]; then
            total_latency=$(awk "BEGIN {printf \"%.2f\", $total_latency + $latency}")
            count=$((count + 1))
        fi
    fi
done

if [ $success -eq 3 ]; then
    status="ok"
elif [ $success -gt 0 ]; then
    status="degraded"
else
    status="down"
fi

if [ $count -gt 0 ]; then
    avg_latency=$(awk "BEGIN {printf \"%.2f\", $total_latency / $count}")
else
    avg_latency="-"
fi

mkdir -p "$LOG_DIR"
echo "$TIMESTAMP,$status,$avg_latency,$success/3" >> "$LOG_FILE"