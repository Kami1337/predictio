# google-trends-crawler

Symfony console app that crawls [Sofascore](https://www.sofascore.com) for upcoming sports events and stores them in MariaDB. For each event it captures the teams, kickoff time, venue (name, city, country, capacity) and a popularity proxy (vote totals).

> **Heads up.** Sofascore's API is unofficial and ToS-restricted. Don't run this on a public schedule or against their rate limits without thinking through the legal/ethical side.

## Requirements

- PHP **8.4+** with extensions: `pdo_mysql`, `curl`, `pcntl`, `intl`, `mbstring`
- Composer 2.x
- MariaDB **10.6+** (or MySQL 8.x) — listening on `127.0.0.1:3306`
- A modern system `libcurl` (8.x). PHP's stock `libcurl4` on Ubuntu 22.04 is 7.81 and is fingerprinted/blocked by Sofascore's CDN. See [libcurl workaround](#libcurl-workaround) below.

## Setup

### 1. Install PHP, Composer, and required extensions

```bash
sudo apt update
sudo apt install -y php8.4 php8.4-cli php8.4-mysql php8.4-curl php8.4-intl php8.4-mbstring composer
```

### 2. Install MariaDB and create the database

```bash
sudo apt install -y mariadb-server
sudo systemctl start mariadb
sudo mysql -e "
  CREATE DATABASE IF NOT EXISTS google_trends_crawler CHARACTER SET utf8mb4;
  CREATE USER IF NOT EXISTS 'app'@'localhost' IDENTIFIED BY 'app';
  GRANT ALL ON google_trends_crawler.* TO 'app'@'localhost';
  FLUSH PRIVILEGES;
"
```

### 3. Install Composer dependencies

```bash
composer install
```

### 4. Configure the database URL

The default in `.env` points at the local MariaDB above:

```
DATABASE_URL="mysql://app:app@127.0.0.1:3306/google_trends_crawler?serverVersion=10.6.23-MariaDB&charset=utf8mb4"
```

If you use different credentials or a remote DB, put your override in `.env.local` (gitignored):

```bash
echo 'DATABASE_URL="mysql://user:pass@host:3306/dbname?serverVersion=10.6&charset=utf8mb4"' > .env.local
```

### 5. Run database migrations

```bash
php bin/console doctrine:database:create --if-not-exists
php bin/console doctrine:migrations:migrate --no-interaction
```

### 6. Create a login user

All routes are protected by authentication except `/login`.

```bash
php bin/console app:user:create admin@example.com 'ChangeMe123!'
```

Then sign in at `/login`.

## Usage

The crawler is a single console command:

```bash
# Default: all supported sports, next 7 days
php bin/console app:crawl

# A subset of sports
php bin/console app:crawl --sports=football,tennis,basketball

# A narrower date range
php bin/console app:crawl --days=3

# Combined
php bin/console app:crawl --sports=football --days=2
```

Re-runs are idempotent — events are upserted on the unique `sofascore_id`.

## BigQuery integration

The project includes a reusable BigQuery wrapper service at `src/Service/BigQueryService.php` and a verification command at `app:bigquery:verify`.

### Credentials and least privilege

1. Put your service account JSON in `secrets/bigquery-service-account.json`.
2. Keep the file local only — `secrets/*.json` is gitignored.
3. Configure `.env.local` with your GCP settings:

```bash
cat >> .env.local <<'EOF'
BIGQUERY_PROJECT_ID=your-gcp-project-id
BIGQUERY_DATASET=your_dataset
BIGQUERY_LOCATION=EU
BIGQUERY_CREDENTIALS_PATH=secrets/bigquery-service-account.json
EOF
```

Recommended IAM for the service account:

- `roles/bigquery.jobUser` on the billing/query project
- `roles/bigquery.dataViewer` on datasets you only read from
- `roles/bigquery.dataEditor` only if you plan to use `BigQueryService::insertRows()`

### Verify the integration

```bash
ddev exec 'php bin/console app:bigquery:verify'
```

Optional overrides:

```bash
ddev exec 'php bin/console app:bigquery:verify --dataset=analytics --sql="SELECT CURRENT_DATE() AS today" --max-bytes-billed=1048576'
```

The verification command checks:

- the service account JSON file is present and readable
- credentials can authenticate against BigQuery
- the configured dataset exists (if one is configured)
- a small read-only query can run successfully

### Using the service in your own code

`BigQueryService` is autowired by Symfony. It provides:

- `runQuery()` for parameterized read queries
- `dataset()` for direct SDK access when needed
- `insertRows()` for explicit streaming inserts
- `verify()` for smoke tests and diagnostics

## Claude API integration

The project includes a cURL-based Claude API client at `src/Service/ClaudeCurlService.php` and a test command at `app:claude:test`.

### Setup

1. Get an API key from [Anthropic Console](https://console.anthropic.com).
2. Add it to `.env.local` (gitignored):

```bash
echo 'CLAUDE_API_KEY=sk-ant-...' >> .env.local
```

### Test the integration

```bash
ddev exec 'php bin/console app:claude:test'
```

Optional parameters:

```bash
ddev exec 'php bin/console app:claude:test \
  --prompt="Your custom prompt" \
  --model="claude-sonnet-4-20250514" \
  --max-tokens=256'
```

### Using the service in your own code

`ClaudeCurlService` is autowired by Symfony. It provides:

- `messages()` for sending prompts with configurable model and API version

Example:

```php
$response = $claudeService->messages(
    [['role' => 'user', 'content' => 'Hello Claude']],
    model: 'claude-sonnet-4-20250514',
    maxTokens: 256,
    apiVersion: '2025-01-15' // See Anthropic API docs for latest version
);
```

**Note:** If you get a `400 anthropic-version` error, update the `apiVersion` parameter to match the latest supported version from [Anthropic's API reference](https://docs.anthropic.com/api/).

### Inspecting the data


```sql
-- Top 10 most popular upcoming events
SELECT sport, tournament, home_team, away_team, venue_name, venue_city, total_votes
FROM event
WHERE starts_at >= NOW()
ORDER BY total_votes DESC
LIMIT 10;
```

### Scheduling

Add to crontab for periodic refresh (every 6 hours):

```cron
0 */6 * * * cd /path/to/google-trends-crawler && php bin/console app:crawl >> var/log/crawl.log 2>&1
```

## How it works

1. For each `(sport, date)` pair, hits `https://api.sofascore.com/api/v1/sport/{sport}/scheduled-events/{YYYY-MM-DD}`.
2. For each event returned, concurrently fetches `/event/{id}` (for venue) and `/event/{id}/votes` (for popularity).
3. Upserts into the `event` table (unique on `sofascore_id`).

The HTTP client (`src/Service/SofascoreClient.php`) sends a full Chrome-134 desktop header set to look like a real browser navigation.

## libcurl workaround

Sofascore is fronted by Cloudflare/Fastly which fingerprints the TLS handshake. PHP's stock `libcurl4` on Ubuntu 22.04 is **7.81 / OpenSSL 3.0.2** and consistently returns `HTTP 403`, even with perfect headers. A modern `libcurl` (≥8.x) is accepted.

`bin/console` detects whether `/home/linuxbrew/.linuxbrew/opt/curl/lib` exists and, if so, re-execs PHP with `LD_LIBRARY_PATH` pointing at that newer libcurl. This is host-specific:

- If you're using **Homebrew on Linux** with `brew install curl`, it Just Works.
- If you have a newer libcurl elsewhere, edit the path constant in `bin/console`.
- If you're on a host with a recent libcurl as the system default (modern Debian/Ubuntu, Alpine 3.19+, etc.), the bootstrap is a no-op.
- Otherwise, install a newer libcurl or switch to shelling out to the system `curl` binary in `SofascoreClient`.

## Schema

`event` table — one row per Sofascore event id:

| Column           | Type           | Notes                                       |
|------------------|----------------|---------------------------------------------|
| `id`             | int, PK        | Local autoincrement                         |
| `sofascore_id`   | int, unique    | Upstream event id                           |
| `slug`           | string         | e.g. `arsenal-burnley`                      |
| `sport`          | string, idx    | `football`, `tennis`, …                     |
| `tournament`     | string         | e.g. `Premier League`                       |
| `home_team`      | string         |                                             |
| `away_team`      | string         |                                             |
| `starts_at`      | datetime, idx  | UTC                                         |
| `status`         | string         | `notstarted`, `inprogress`, `finished`, …   |
| `venue_name`     | string, null   |                                             |
| `venue_city`     | string, null   |                                             |
| `venue_country`  | string, null   |                                             |
| `venue_capacity` | int, null      |                                             |
| `vote_home`      | int, null      | Sofascore who-will-win vote count           |
| `vote_draw`      | int, null      |                                             |
| `vote_away`      | int, null      |                                             |
| `total_votes`    | int, null      | Sum — popularity proxy                      |
| `crawled_at`     | datetime       | Last refresh                                |

## Project layout

```
src/
├── Command/CrawlCommand.php       # bin/console app:crawl
├── Command/BigQueryVerifyCommand.php
├── Command/ClaudeTestCommand.php
├── Entity/Event.php
├── Repository/EventRepository.php
└── Service/
    ├── BigQueryService.php        # Google BigQuery wrapper + credential validation
    ├── ClaudeCurlService.php      # Claude API cURL client
    ├── SofascoreClient.php        # HTTP client with Chrome-spoofed headers
    └── EventCrawler.php           # Orchestrates fetch + persist
secrets/.gitignore                 # Keeps local service account JSON files out of Git
migrations/                        # Doctrine migrations
bin/console                        # Includes libcurl bootstrap
```
