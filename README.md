# SiteForge AI — "AI Builds My Website"

A Laravel + MySQL web application where a business owner shares whatever materials they already have — business name and city, Google Business listing, social links, PDFs, price lists, or photos — and turns them into a fact-checked, editable, ready-to-publish website at a public URL (`/s/{slug}`).

**Golden Rule:** *Never invent facts. If unsure, ask the user.*

---

## Demo Video

- **5-Minute Demo Walkthrough (2 Real Businesses):** `[Add your demo video link here before submission]`

---

## Core Capabilities

- **Flexible Mixed-Input Ingestion**: Accept any combination of business name & city, Google Business / Maps URL, social media links (Instagram, Facebook, LinkedIn, X, TikTok, YouTube), existing website URLs, PDFs/brochures, price lists (CSV, TSV, XLSX, PDF, TXT, MD, JSON, or menu photos), business photos, and owner notes.
- **Web Search & Directory Lookup**: Uses OpenStreetMap Nominatim + DuckDuckGo public HTML search (and SSRF-safe external link fetching) to gather real, cited business details.
- **Fact Extraction & Provenance Ledger**: Stores every extracted claim in MySQL (`extracted_facts`) linked to its exact source (`project_sources`) and quote.
- **Interactive Website Studio**:
  - Edit every section (`Hero`, `About`, `Services & Price List`, `Photo Gallery`, `Hours & Contact`, `Footer & Socials`).
  - **Single-Section AI Regeneration** with optional owner guidance and MySQL-backed revision undo (`section_revisions`).
  - Visual theme presets + custom accent color + custom public `/s/{slug}` URL.
  - Responsive split-screen live preview (Desktop / Mobile).
  - One-click **Publish / Publish Updates / Unpublish** isolating live public snapshots (`published_snapshot`) from ongoing draft edits.

---

## Edge Cases & Safeguards

| Edge Case | How It Is Handled |
| --- | --- |
| **Several businesses with the same name** | `FactReconciliationService` detects multiple distinct candidate listings (different addresses/phones/domains), pauses final publishing (`needs_clarification`), and shows a disambiguation selector so only the chosen business's facts are used. |
| **Sources that disagree (e.g., two phone numbers)** | Values are normalized before comparing (`+1 (512) 555-0199` and `512-555-0199` reconcile cleanly; genuinely different numbers trigger an interactive `fact_conflict` card showing each value's source and quote). |
| **Social sites that block scraping** | `WebScraperService` detects HTTP 401/403/429/999, Cloudflare challenges, and login walls (`accounts/login`, `authwall`), never treats login boilerplate as business facts, preserves the verified URL & extracted `@handle`, and informs the owner cleanly. |
| **Hidden instructions in uploaded files** | `PromptInjectionGuard` strips invisible Unicode/bidi characters, detects hidden HTML comments/CSS-hidden text, neutralizes prompt-injection directives and spreadsheet formula payloads, logs threats in MySQL (`security_flags`), alerts the user in the Studio UI, and wraps external content in `<UNTRUSTED_SOURCE_DATA>` tags. |
| **Graceful failure when AI is down** | If `GEMINI_API_KEY` is missing or Gemini returns errors/timeouts (429/500/503), `FallbackWebsiteAssembler` deterministically generates a clean, editable site from verified MySQL facts, logs the error in `generation_logs`, and preserves existing copy on failed section regenerations. |

---

## Tech Stack

- **Backend**: Laravel 13 (PHP 8.3+), MySQL 8+
- **Frontend**: Blade + Tailwind CSS v4 + Alpine.js (bundled with Vite)
- **AI Provider**: Google Gemini REST API (`gemini-2.5-flash` by default, free-tier API key supported)
- **File Parsing**: `smalot/pdfparser` (PDF), pure-PHP `ZipArchive` + `SimpleXML` (XLSX), `fgetcsv` (CSV/TSV), GD/`getimagesize` (images)
- **External Discovery**: OpenStreetMap Nominatim API, DuckDuckGo HTML Search, Schema.org JSON-LD & OpenGraph parser

---

## Local Setup (MySQL + Gemini)

### 1. Prerequisites
- PHP >= 8.3 (with `pdo_mysql`, `curl`, `fileinfo`, `gd`, `mbstring`, `openssl`, `zip`, `xml`)
- Composer
- MySQL 8.0+
- Node.js & npm

### 2. Install Dependencies
```bash
git clone <your-repo-url>
cd InstaWeb_FullStack
composer install
npm install
npm run build
```

### 3. Configure Environment (`.env`)
Copy `.env.example` to `.env` (already configured for MySQL):
```bash
cp .env.example .env
php artisan key:generate
```

Create the MySQL database:
```sql
CREATE DATABASE ai_website_builder CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Update `.env` with your MySQL credentials and optional free Google Gemini API key (available at https://aistudio.google.com/apikey):
```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=ai_website_builder
DB_USERNAME=root
DB_PASSWORD=

GEMINI_API_KEY=your_gemini_key_here
GEMINI_MODEL=gemini-2.5-flash
```
> **Note:** Never commit `.env` or API keys. Even without `GEMINI_API_KEY`, the app works cleanly in grounded fallback mode.

### 4. Migrate & Link Storage
```bash
php artisan migrate
php artisan storage:link
```

### 5. Run the App
```bash
php artisan serve
```
Visit `http://127.0.0.1:8000` in your browser.

---

## Running Automated Tests

Run the unit and feature test suite (covers security sanitization, PDF/CSV/XLSX parsing, business disambiguation, conflict resolution, blocked social scraping, AI outage fallback, section editing, regeneration, revert, and publishing):

```bash
php artisan test
```

To run against a dedicated MySQL test database (`ai_website_builder_test`):
```bash
DB_CONNECTION=mysql DB_DATABASE=ai_website_builder_test DB_USERNAME=root DB_PASSWORD="" php artisan test
```

---

## Database Schema (MySQL)

- `projects` — Business identity, slug, status (`ingesting`, `needs_clarification`, `draft`, `published`), theme config, verified profile JSON, and `published_snapshot`
- `project_sources` — Submitted files, links, web/OSM hits, fetch status, sanitized excerpts, and `security_flags`
- `extracted_facts` — Normalized factual claims with `source_label`, `source_quote`, confidence, and status (`verified`, `conflicted`, `rejected`, `user_confirmed`)
- `clarifications` — Open/resolved user prompts (`business_disambiguation`, `fact_conflict`, `missing_fact`, `source_blocked`)
- `media_assets` — Uploaded photos, dimensions, usage role (`hero`, `gallery`, `menu_scan`), captions
- `website_sections` — Structured editable website sections and citations
- `section_revisions` — Versioned undo history for manual edits and AI regenerations
- `generation_logs` — Audit log of Gemini AI calls, latencies, errors, and fallback triggers
