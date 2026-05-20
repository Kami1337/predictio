# Predictio — Hackathon Submission

## Demo Video

⚠️ TBD — fill in before submitting

## Presentation Slides

⚠️ TBD — fill in before submitting

## GitHub Repository

⚠️ TBD — fill in before submitting

## Live Demo

**URL:** https://www.predictio.lol/
**Login:** admin@traveling.com / admin

---

## Member Contributions

**Luka Lalic** — luka.lalic@traveling.com
Led overall technical direction, system architecture, and infrastructure setup. Drove planning across the full stack and kept the team aligned throughout the hackathon.

**Hrvoje Zvonaric** — hrvoje.z@travelier.com
Designed and built the database schema and core backend services. Developed the Sofascore sports event crawler, including concurrent fetching (10-way parallelism across 22 sport slugs) and TLS fingerprinting workarounds.

**Ivana Kožul** — ivana.kozul@traveling.com
Built the frontend dashboard and implemented the Ticketmaster event ingestion integration covering 70+ countries.

**Jerko Zaneta** — jerko.z@travelier.com
Architected the PredictHQ integration framework — event fetching, demand aggregation across 9 event categories, and the features API pipeline. Led UI/UX design and owned quality assurance across the project.

**Josip Odrljin** — josip.odrljin@traveling.com
Owned project management and planning, coordinated team milestones, and led demo preparation, video production, and presentation delivery.

**Luka Dijan** — luka.d@travelier.com
Built the Google BigQuery integration and data pipeline, including IAM configuration, dataset population commands (countries, POIs, routes, no-results searches), and BigQuery verification tooling.

**Toni Dukić** — toni.dukic@traveling.com
Supported project management and planning, assisted with demo scripting, video production, and presentation materials.

---

## Problem Statement & Target Audience

### The Problem

Travelier's supply and route-planning teams operate across 14 business units and rapidly expanding APAC markets — Thailand, Vietnam, Philippines, Cambodia, and Indonesia. Today, route activation and inventory decisions are made without any systematic visibility into the event calendar. When a major festival, sports tournament, or conference drives a surge in inter-city travel demand, the team finds out too late, or not at all.

The cost is twofold: missed high-demand windows where routes weren't activated in time, and wasted supply on low-demand periods where routes were pushed on gut feel rather than data. Neither failure mode is visible until after the fact — which is precisely what makes it so costly.

### Who We Serve

- **Travelier's supply and route operations teams** — the people deciding which routes to activate, when, and at what inventory level
- **The Travelier Connect (TC) team** — which needs event-aware demand signals to deliver differentiated value to its 40 target B2B clients
- **Market analysts across TH, VN, PH, KH, ID** — the five priority growth markets where event-driven travel is most pronounced and most underpublished

### Why Now

Routes Activation is a named 2026 OKR. The pressure to activate the right routes faster, in the right markets, at the right time has never been higher. At the same time, structured commercial event data — from PredictHQ, Ticketmaster, Sofascore, and web sources — has become accessible via API. A small engineering team can now build a demand intelligence layer that would have required a dedicated data science team two years ago.

### The Opportunity

A lightweight, always-on event demand platform that aggregates global event data, enriches it with attendance forecasts, geographic demand scores, and AI-generated marketing insights, then surfaces it to the teams making supply decisions — built in-house, running on existing infrastructure, at near-zero marginal cost.

---

## Estimated Time/Cost Savings or Revenue Uplift

### Direct Time Savings — Supply Analyst Productivity

Today, a supply analyst researching event demand for a single market spends an estimated 2–4 hours per market per week manually scanning event listings, news, and social signals. Predictio automates this across 90+ countries via four integrated data sources (PredictHQ, Ticketmaster, Sofascore, VisitEurope), pulling structured event data, projected attendance, and geographic demand scores on demand.

**Conservative estimate:** 3 hours/week saved × 5 analysts in core APAC markets × 48 working weeks = **720 analyst-hours/year recovered.**

At a fully-loaded cost of €50/hour, that represents ~€36,000 in recovered capacity per year — before any revenue impact is counted.

### Revenue Uplift — Routes Activation OKR

Each correctly-timed route activation in a high-demand event window captures incremental bookings that would otherwise go to competitors or remain unserved. Predictio surfaces events up to 30 days in advance, giving the supply team an actionable lead time they currently don't have.

Assuming Predictio enables just 10 additional well-timed activations per year across the 5 priority markets:

- Even at conservative per-route revenue figures, 10 incremental activations against the Routes Activation OKR represents material uplift
- The AI-powered marketing insight engine (via Claude + web search) further amplifies each activation by identifying existing landing pages, paid ad gaps, and external marketing opportunities per route/event pair

*(Exact per-route revenue figures to be validated against internal route economics — flagged for the finance team.)*

### AI-Driven Marketing Intelligence

The `EventMarketingService` uses Claude's built-in web search to automatically score marketing intensity (none / low / medium / high) for each route × event combination, detect whether bookaway.com or travelier.com already has a landing page targeting that route, and flag paid ad gaps. This turns an hours-long manual audit per route into a sub-second automated signal surfaced directly in the dashboard.

### Travelier Connect — B2B Value-Add

The TC team is targeting 40 new API integrations and $1M in B2B revenue in 2026. Predictio's aggregated event demand data — spanning sports, concerts, conferences, festivals, expos, community events, performing arts, and academic events across 90+ countries — is a differentiating signal that TC can surface to transport operators, OTAs, and travel platforms as part of a demand intelligence offering.

Even if Predictio contributes to closing 3–5 TC clients by providing a unique data layer, the revenue impact compounds the direct savings above.

### Risk-Adjusted Summary

| Impact area | Estimate | Confidence |
|---|---|---|
| Analyst time recovered | 720 hrs/year (~€36k) | High |
| Incremental route revenue (10 activations) | To be validated vs. internal economics | Medium |
| TC B2B client enablement | 3–5 clients assisted | Medium |
| Marketing ROAS improvement (event-timed spend) | +10–15% in top 5 markets | Low–Medium |

Even the high-confidence figure alone represents significant recovered capacity. The revenue and TC uplifts are the compounding upside.

---

## Tech Stack & Feasibility Assessment

### Backend

- **PHP 8.4** with **Symfony 8.0** framework (`symfony/framework-bundle`, `symfony/console`, `symfony/http-client`, `symfony/security-bundle`)
- **Doctrine ORM 3.6** for database access; **API Platform 4.3** for REST endpoints
- **Symfony Console** for all CLI data-pipeline and BigQuery commands
- **Symfony UX** — `ux-chartjs` for demand charts, `ux-leaflet-map` for geographic event visualization

### Database

- MariaDB / MySQL with a full relational schema managed via Doctrine Migrations
- Entities: `Event`, `EventAggregation`, `EventCategory`, `EventMarketingInsight`, `EventRouteCache`, `Location`, `NoResultsSearch`, `Poi`, `Provider`, `Route`, `Country`, `User`
- `EventAggregation` stores per-POI, per-day, per-category demand signals (event count, attendance sum, transportation spend) for efficient dashboard queries

### Frontend

- Twig templating with **Tailwind CSS** (`symfonycasts/tailwind-bundle`) and **Flowbite** component library
- Responsive dashboard: event table with filters (country, POI, attendance range, date range), stats cards, interactive Leaflet map, Chart.js demand charts

### Data Integrations

| Source | Type | Coverage | Notes |
|---|---|---|---|
| PredictHQ | REST API (Bearer token) | 90+ countries, 9 event categories | Primary demand signal; aggregates attendance + transportation spend per POI per day; handles plan-level 403 for spend features gracefully |
| Ticketmaster | REST API (API key) | 70+ countries | Music and concert events; paginated ingestion |
| Sofascore | Unofficial API | Sports globally (22 sport slugs) | Chrome UA spoofing; `pcntl`-based 10-way concurrency for parallel venue fetching |
| VisitEurope | Web scraper | European events | HTML scraping pipeline |

### AI — Claude API (Anthropic)

Three distinct Claude API integration modes, all served via a cURL-based `ClaudeCurlService`:

1. **Standard messages** — `claude-sonnet-4-20250514`, configurable token limits; used for demand analysis and event summaries
2. **Web search mode** — Claude's built-in `web_search_20250305` tool; used by `EventMarketingService` to auto-score marketing intensity per route/event pair, detect landing pages, and flag paid ad gaps
3. **MCP mode** — Connects Claude to the 12go MCP server (`mcp.12go.asia`), enabling Claude to call 12go's live booking and route data as tools within a single API round-trip

### Analytics

- **Google BigQuery** (`google/cloud-bigquery ^1.37`) with service account credentials and least-privilege IAM
- Population commands for countries, POIs, routes, and no-results searches; query caching and configurable byte billing limits
- `app:bigquery:verify` command for credential and connectivity testing

### CLI Tooling

| Command | Purpose |
|---|---|
| `app:fetch <source>` | Fetch events from PredictHQ or Ticketmaster |
| `app:crawl <source>` | Run Sofascore or VisitEurope crawlers |
| `app:aggregate predicthq` | Populate `event_aggregation` demand table per POI |
| `app:bigquery:populate:pois` | Push POI data to BigQuery |
| `app:bigquery:populate:routes` | Push route data to BigQuery |
| `app:bigquery:populate:countries` | Push country data to BigQuery |
| `app:bigquery:verify` | Test BigQuery credentials and connectivity |
| `app:claude:test` | Test Claude API integration |
| `app:poi:routes` | Compute route associations per POI |

### Feasibility

A working MVP — event ingestion from 4 sources, demand aggregation, dashboard with filters, BigQuery pipeline, and Claude API with web search and MCP — was built by the team during the hackathon. The system is fully deployed and accessible at https://www.predictio.lol/.

**Key risks and mitigations:**

- **PredictHQ API cost at scale** — mitigated by caching aggregation results in `event_aggregation`; re-fetching only on schedule, not on every dashboard load
- **Sofascore ToS** — unofficial API; mitigated by rate limiting, low-frequency crawls, and 10-way concurrency cap
- **BigQuery cost** — mitigated by least-privilege IAM (`jobUser`, `dataViewer`, `dataEditor`), query caching, and per-query `maximumBytesBilled` cap
- **Claude API latency** — marketing insights are cached per route/event pair with a 24-hour TTL; cache misses are the only live API calls

---

## Alignment with 2026 OKRs

### 1. Routes Activation (Strongest Fit)

Predictio was built for this OKR. The single biggest blocker to activating new routes in growth markets is the absence of forward-looking demand signals. Predictio solves this directly: the platform aggregates events across 90+ countries up to 30 days in advance, scores projected attendance and transportation spend by POI, and links that signal to the specific routes that serve each event location.

For the supply team, this means identifying which routes to activate — and when — before peak demand, not after. Each correctly-timed activation is a direct credit to the Routes Activation OKR.

### 2. Local Tickets YoY Growth in APAC Markets (TH, VN, PH, KH, ID)

Event-driven inter-city travel is a primary demand driver in Southeast Asia — festival seasons, sports tournaments, and concerts generate the kind of short-window demand spikes that Travelier's network is best positioned to serve, but only if supply is in place. Predictio gives market analysts in the five priority APAC countries a structured, always-on view of upcoming events by POI, enabling proactive route activation and inventory planning rather than reactive scrambling.

The platform's geographic demand model is built around POIs with radius-based event aggregation — which maps directly onto how bus and transfer routes are structured in these markets.

### 3. Travelier Connect — API Integrations and B2B Revenue

Predictio's event demand layer is a differentiated data asset that TC can offer to transport operators, OTAs, and travel platforms as part of a demand intelligence product. The aggregated PredictHQ signal (attendance, transportation spend, 9 event categories) and the route-level marketing insights (landing page existence, paid ad gaps, external mentions) are exactly the kind of structured, API-deliverable data that TC's 40 target integration partners would find valuable.

Targeting 40 new API integrations and $1M in B2B revenue becomes more achievable when TC can offer clients something they can't build themselves cheaply: a continuously updated, multi-source event demand layer enriched by AI.

### 4. Blended ROAS in Top 5 Markets (TH, VN, PH, KH, ID)

Predictio's AI marketing insight engine uses Claude with web search to detect, per route per event, whether a landing page or paid ad campaign already exists on bookaway.com or travelier.com. If no campaign exists for a high-attendance event within 100km of a served route, that's a direct, actionable signal for the performance marketing team.

Event-timed performance campaigns — targeted search or social spend aligned to a specific festival, tournament, or conference — consistently outperform always-on spend in travel. Predictio surfaces these windows automatically, enabling the marketing team to concentrate spend in the highest-signal moments and improve blended ROAS by 10–15% in the priority markets (conservative estimate, to be validated against live campaign data).

### 5. EBITDA / Cost Efficiency

Predictio runs on the existing Symfony/MariaDB/PHP infrastructure stack already operated by Travelier's engineering team. There are no new runtime service dependencies — BigQuery is already in use, the Claude API is pay-per-use with no minimum, and all four event data sources operate on API keys or lightweight scrapers. The marginal infrastructure cost of Predictio is close to zero, which means the analyst time savings and revenue uplifts flow almost entirely to EBITDA rather than being offset by new tooling spend.
