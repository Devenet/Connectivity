# Connectivity

Light tool to **monitor an Internet connection** from within a local network.

A bash script pings three servers to check external connectivity and logs the results. A PHP dashboard displays those results by month. Data is stored locally as CSV files. No external dependencies for the dashboard.

![Connectivity dashboard](https://github.com/user-attachments/assets/d832a30d-7240-47d8-a354-a45ccaad96c3)

- **Summary** — uptime %, incident count, offline time, average latency
- **Availability** — one block per 5-minute check, coloured by status
- **Incidents** — list of outage episodes
- **Latency** — one block per 5-minute check, coloured by latency threshold
- **Month selector** — browse past months

---

## Installation

### Requirements

| Component | Details |
|-----------|---------|
| OS | Raspberry Pi OS / Debian / … |
| Shell | bash, ping (`iputils-ping`), awk |
| Web server | Apache 2 / nginx / … |
| PHP | 8.0 or later |

**Optional:** `php-intl` for locale-aware month names (`sudo apt install php-intl`). Without it, English month names are used as fallback.

### Getting the source

Download the last version on the [releases page](https://github.com/Devenet/Connectivity/releases), and unzip the archive in your web root `/var/www/html` as `connectivity`.

Alternatively, if you have Git installed, you can clone the repository.

### Configuration

Inside the folder `/var/www/html/connectivity`, make the script executable:

```bash
sudo chmod +x check.sh
```

_If your setup differs from the default, edit the configuration line `LOG_DIR` both in `check.sh` and `index.php`._


To execute the script every 5 minutes, add a new CRON schedule:

```bash
sudo crontab -e
*/5 * * * * /var/www/html/connectivity/check.sh
```

### Visualize

Browse `http://<your-server>/connectivity/` to display the dashboard.

---

## Documentation

### Structure

```
connectivity/
├── index.php
├── check.sh
└── logs/
    ├── log_2026-01.csv
    ├── log_2026-02.csv
    └── ...
```

Each CSV line:

```
2026-04-15 14:35:01,ok,12.34,3/3
```

Fields: `timestamp, status, avg_latency_ms, targets_reached`

Status is `ok` when all targets respond, `degraded` when some do, `down` when none do.

### Configuration

| Setting | File | Default | Description |
|---------|------|---------|-------------|
| `LOG_DIR` | `check.sh` & `index.php` | `/var/www/html/connectivity/logs` | Where CSV files are written |
| `TARGETS` | `check.sh` | `8.8.8.8 1.1.1.1 9.9.9.9` | IPs to ping |
| `LAT_OK` | `index.php` | `5` | Latency threshold for OK (ms) |
| `LAT_DEG` | `index.php` | `25` | Latency threshold for degraded (ms) |


## License & contributions

Distributed as-is under the [MIT license](LICENSE). Feel free to fork the repository and contribute!

Developed with the help of Claude. [Level D1](https://daliascale.org) on the DALIA scale.
