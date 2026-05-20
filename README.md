# Predictio

> **TL;DR** — B2B analytics dashboard that aggregates upcoming events from PredictHQ, Ticketmaster, Sofascore, and VisitEurope, maps them to Points of Interest, and estimates transport demand + 12go revenue opportunity per event. Live route pricing is fetched via the 12go MCP API and cached in the database.

---

## User Flows

### 1. Dashboard Home (`/`)
- Global stats: total event count, average projected attendance
- Top countries and POIs ranked by event count and estimated transportation spend
- Interactive Leaflet heatmap of upcoming events

### 2. Events List (`/events`)
- Filter by country, POI, provider, attendance range
- Leaflet heatmap updates with filters
- Click any row to open the event detail page

### 3. Event Detail (`/events/{id}`)
Static header (venue map, attendance, category, provider) followed by four async sections loaded in parallel:

| Section | Endpoint | Description |
|---|---|---|
| Routes | `/events/{id}/poi-routes` | Finds all similar POIs by name, queries 12go MCP for live routes + prices for the day before and day of the event |
| Ticket Estimation | `/events/{id}/ticket-estimation` | Reuses the same route data — applies category demand rates and 12go market share to estimate tickets and revenue by vehicle mode |
| Google Ads | `/events/{id}/google-ads` | Asks Claude (with web search) whether 12go/Bookaway/Traveling.com have active ads for this event |
| Transport Overview | `/events/{id}/transport-overview` | Asks Claude to summarise traveller behaviour patterns for this event type |

Route + trip data is fetched once and cached in `event_route_cache` — both the poi-routes and ticket-estimation sections share the same cache row.

### 4. Missing Routes (`/missing-routes`)
Lists route slugs that returned no MCP results — used to identify 12go coverage gaps.

### 5. Data Ingestion (CLI)
```bash
# Fetch events from API providers (PredictHQ, Ticketmaster)
php bin/console app:fetch

# Crawl events from web providers (Sofascore, VisitEurope)
php bin/console app:crawl

# Compute daily aggregations
php bin/console app:aggregate

# Push data to BigQuery
php bin/console app:bigquery:populate-routes
php bin/console app:bigquery:populate-countries
php bin/console app:bigquery:populate-pois
```

---

## Tech Stack

### Backend
| | |
|---|---|
| Language | PHP 8.4+ — strict types throughout |
| Framework | Symfony 8.0 |
| ORM | Doctrine ORM 3.6 + Migrations 4.0 |
| HTTP client | Symfony HttpClient + cURL |

### Frontend
| | |
|---|---|
| Templates | Twig |
| CSS | Tailwind CSS 3 (via symfonycasts/tailwind-bundle) + Flowbite |
| Maps | Symfony UX Leaflet Map |
| Charts | Symfony UX Chartjs |
| JS | Stimulus controllers (Symfony UX) |

### Infrastructure
| | |
|---|---|
| Database | MariaDB 10.6+ / MySQL 8 |
| Data warehouse | Google Cloud BigQuery |
| Local dev | Docker + ddev |

### External Services
| Service | Purpose |
|---|---|
| PredictHQ | Event data + attendance forecasts |
| Ticketmaster API | Concert and live event discovery |
| Sofascore (unofficial) | Sports events |
| VisitEurope | European tourism events |
| 12go MCP (`mcp.12go.asia/mcp`) | Live route search + pricing via JSON-RPC 2.0 |
| Anthropic Claude API | AI insights + web search |
| Google Cloud BigQuery | Analytics data warehouse |

---

## Software Architecture

### Directory Structure
```
src/
├── Command/        # CLI commands — data ingestion and BigQuery sync
├── Controller/     # HTTP controllers (Dashboard, Event, Security, MissingRoutes)
├── Entity/         # Doctrine ORM entities
├── Repository/     # Custom Doctrine query methods
├── Security/       # Form login authenticator
├── Service/        # External API clients and business logic
└── Twig/           # Custom filters: country_flag, attendance_short

templates/
├── base.html.twig
├── dashboard/      # Home and events list
├── event/          # Event detail page + async partials
├── missing_routes/
└── security/       # Login page

assets/controllers/
├── async_load_controller.js   # Fetches a URL and injects HTML into the element
└── map_heatmap_controller.js  # Custom Leaflet circle styling for heatmap
```

### Pluggable Event Sources

All providers implement one of two interfaces, discovered automatically via Symfony DI tags — adding a new source requires only implementing the interface:

```
EventCrawlerInterface       → Sofascore, VisitEurope  (web scraping)
EventApiConnectorInterface  → PredictHQ, Ticketmaster  (REST APIs)
```

### Async Page Sections

Event detail partials are loaded by the Stimulus `async-load` controller. Each section fires an independent `fetch()` and injects the HTML response, keeping the initial page load instant.

### Shared MCP Data + Cache

`EventController::collectRouteTrips()` is the single point for 12go route fetching. Both async endpoints call it; results are cached in `event_route_cache` on first call:

```
Browser
  ├── GET /events/{id}/poi-routes        ─┐
  └── GET /events/{id}/ticket-estimation ─┴─ collectRouteTrips()
                                               ├── check event_route_cache (DB)
                                               ├── miss → call 12go MCP for each route × 2 dates
                                               ├── persist JSON to event_route_cache
                                               └── hydrate Route + POI entities from cached IDs
```

Concurrent requests that both miss the cache will both fetch live data; the one that writes second hits a unique constraint which is silently ignored — subsequent requests will read from cache.

### POI Similarity Matching

When querying routes, the first word of the POI name is used as a keyword to find all related POIs (e.g. "Venice" matches "Venice", "Venice Airport", "Venice Bus Station"). Routes are then queried across all matching POIs in a single `OR` query.

---

## Database / Data

### Entity Relationships

```
Country ──< Poi ──< Location ──< Event >── EventCategory
                │                │
                │                └── Provider
                │
                ├──< Route (fromStation → Poi, toStation → Poi)
                └──< EventAggregation

Event ──── EventRouteCache         (1:1, MCP cache)
Event ──< EventMarketingInsight >── Route
```

### Tables

| Table | Description |
|---|---|
| `country` | ISO 3166-1 alpha-2 (`country_iso_1`, 2 chars) and alpha-3 (`country_iso_2`, 3 chars) |
| `poi` | Points of Interest — cities, airports, bus stations. Has lat/lon centre + `radius_km` for geo-matching |
| `location` | Specific venue coordinates, linked to a POI |
| `event` | Core record — name, datetime, projected attendance; linked to location, category, provider |
| `event_category` | Category lookup (festivals, sports, expos, concerts, …) |
| `provider` | Data source (predicthq, ticketmaster, sofascore, visiteurope) |
| `route` | Transport corridor between two POIs with historical `booking_count` |
| `event_aggregation` | Daily roll-ups of event count, attendance, and estimated transport spend per POI/category/provider |
| `event_route_cache` | JSON blob of MCP trip data keyed on `event_id` (one row per event) |
| `event_marketing_insight` | Per-event per-route AI marketing analysis with predicted revenue |
| `no_results_search` | Route slugs that returned no MCP results — coverage gap tracker |
| `user` | App users (email + bcrypt password) |

### Geo Matching

Incoming events are assigned to the closest POI whose radius covers the event coordinates:

```sql
ST_Distance_Sphere(POINT(poi.longitude, poi.latitude), POINT(:lon, :lat)) <= poi.radius_km * 1000
```

### Migrations

26 Doctrine migrations. Run with:
```bash
php bin/console doctrine:migrations:migrate
```

### BigQuery

Three sync commands push aggregated data to BigQuery for warehouse-level analytics. Configure via env vars — see [Local Setup](#local-setup).

---

## Security

### Authentication
- Form-based login at `/login` — all other routes require `ROLE_USER`
- Passwords hashed with bcrypt (`auto` algorithm)
- CSRF token validated on login form via Symfony's `CsrfTokenBadge`
- Post-login redirect uses `TargetPathTrait` to return to the original destination

### Credentials

All secrets are kept out of version control. Configure in `.env.local` (git-ignored):

| Variable | Description |
|---|---|
| `APP_SECRET` | Symfony app secret — used for CSRF and signed URLs |
| `CLAUDE_API_KEY` | Anthropic `sk-ant-*` key |
| `TICKETMASTER_API_KEY` | Ticketmaster REST API key |
| `PREDICTHQ_API_KEY` | PredictHQ bearer token |
| `BIGQUERY_CREDENTIALS_PATH` | Path to GCP service account JSON (default: `secrets/bigquery-service-account.json`) |
| `BIGQUERY_PROJECT_ID` | GCP project |
| `BIGQUERY_DATASET` | BigQuery dataset name |
| `BIGQUERY_LOCATION` | BigQuery region (e.g. `EU`) |

The `secrets/` directory is git-ignored. Never commit `.env.local` or service account JSON files.

### Known Limitations
- No login rate limiting (brute force is possible)
- Logout via GET request (CSRF risk — should be POST + CSRF token)
- No per-resource authorisation — all authenticated users can access all data

---

## Local Setup

**Requirements:** PHP 8.4+, Composer, ddev (Docker)

```bash
# 1. Clone and install
git clone git@github.com:Kami1337/predictio.git
cd predictio
composer install

# 2. Configure environment
cp .env .env.local
# Fill in: DATABASE_URL, CLAUDE_API_KEY, TICKETMASTER_API_KEY,
#          PREDICTHQ_API_KEY, BIGQUERY_* vars

# 3. Start ddev (MariaDB + web server)
ddev start

# 4. Run migrations
php bin/console doctrine:migrations:migrate

# 5. Create a login user
php bin/console app:user:create admin@example.com 'YourPassword'

# 6. Build assets
php bin/console tailwind:build
php bin/console asset-map:compile

# 7. Ingest initial data
php bin/console app:fetch
php bin/console app:crawl
```

Visit `http://localhost` and log in.
