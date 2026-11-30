# Architectural Decisions (`DECISIONS.md`)

This document outlines the key technical choices made while building **SiteForge AI ("AI Builds My Website")**, what was intentionally cut from initial scope, and what comes next.

---

## Key Architectural Decisions

### 1. Provenance-First Fact Ledger Before AI Copywriting
Instead of feeding raw uploaded text directly into an LLM to generate final HTML, the pipeline separates **Ingestion -> Fact Extraction -> Reconciliation -> Website Generation**:
- Every claim is persisted in `extracted_facts` with a `source_label` and `source_quote`.
- AI extraction responses are cross-checked (`isGroundedInCorpus`) so hallucinated phone numbers, emails, or prices are discarded.
- Website sections read from `verified_profile`, and the prompt explicitly forbids inventing missing hours, phone numbers, testimonials, or years in business.

### 2. Normalization-Aware Conflict & Disambiguation Engine
- **Same-Name Businesses**: Public OpenStreetMap Nominatim + web search hits are clustered into candidate businesses. If 2+ distinct candidates exist with different addresses or domains, publishing is paused (`needs_clarification`) until the user selects the matching listing or opts to use only their own uploaded files.
- **Disagreeing Sources**: Single-valued fields (`phone`, `email`, `address`, `hours`, `website`) are normalized prior to comparison (e.g., `+1 (512) 555-0199` and `512-555-0199` match without raising false conflicts; `42 Market St` and `42 Market Street` reconcile cleanly). Genuine disagreements raise a `fact_conflict` clarification displaying each source and quote.

### 3. Defense-in-Depth Against Hidden File Instructions & Scraping Traps
- **Prompt Injection Defense (`PromptInjectionGuard`)**: Strips zero-width/bidi Unicode characters, inspects HTML comments and CSS-hidden elements (`display:none`, `font-size:0`), quarantines spreadsheet formula payloads (`=cmd|...`), strips instruction-override lines before storage/AI calls, logs `security_flags` in MySQL, surfaces a visible Studio alert, and wraps external content inside `<UNTRUSTED_SOURCE_DATA>` delimiters.
- **SSRF Protection (`UrlSafetyGuard`)**: Rejects non-HTTP(S) schemes and private/loopback/metadata IP ranges before fetching user-submitted URLs.
- **Honest Social Scraping Block Handling**: Social networks (Instagram, Facebook, LinkedIn, X) regularly return HTTP 401/403/429/999 or login walls. Rather than pretending to scrape or ingesting boilerplate ("Log in to Instagram"), the scraper classifies the block (`blocked_by_site` / `login_required`), preserves the verified URL and `@handle` parsed from the URL path, searches public web snippets if enabled, and prompts the owner optionally to paste bio text.

### 4. Deterministic Fallback & Non-Destructive Section Regeneration
- If `GEMINI_API_KEY` is absent or Gemini returns HTTP 429/5xx/timeout/invalid JSON, `FallbackWebsiteAssembler` produces a complete, themed, responsive website strictly from verified MySQL facts.
- Every AI attempt and fallback event is recorded in `generation_logs`.
- Single-section regeneration creates a `section_revisions` snapshot on success and leaves existing section content intact on AI failure.

### 5. Pure-PHP Document Parsing Over Heavy Native Dependencies
- Uses `smalot/pdfparser` for PDFs, native `ZipArchive` + `SimpleXML` for `.xlsx`, and `fgetcsv` for `.csv`/`.tsv`, avoiding system-level `libreoffice`/`poppler` installation requirements on developer machines.

### 6. Published Snapshot Isolation
- Clicking **Publish Website** freezes visible ordered sections and theme config into `projects.published_snapshot` in MySQL. Owners can keep iterating on draft sections and previewing at `/projects/{id}/preview` without exposing unfinished edits at the public `/s/{slug}` URL until clicking **Publish Updates**.

---

## What We Cut (Intentional Scope Limits)

1. **User Accounts & Multi-Tenant Billing**: Skipped login/registration and Stripe subscriptions so reviewers and single business owners can test the ingestion-to-publish flow immediately with zero signup friction.
2. **Async Queue Workers for Ingestion**: Ingestion runs synchronously inside the request lifecycle (typically 1–4 seconds) so local evaluators only need `php artisan serve` + MySQL without running a separate `queue:work` daemon.
3. **Headless Browser Scraping (Puppeteer/Playwright) for Social Walls**: Intentionally avoided automating logins or bypassing anti-bot walls on social platforms; instead treats blocked responses honestly and preserves verified links/handles.
4. **Freeform Drag-and-Drop Canvas**: Chose structured, theme-driven responsive sections (`Hero`, `About`, `Services`, `Gallery`, `Contact`, `Footer`) over arbitrary x/y positioning so generated sites stay mobile-friendly and accessible across edits and regenerations.
5. **Custom Domain DNS Provisioning**: Public sites publish to clean local/hosted `/s/{slug}` routes rather than managing TLS certificates and CNAME verification.

---

## What's Next

1. **Background Queue Pipeline + Live Progress Stream**: Move scraping/search/AI extraction to Laravel queued jobs with real-time progress updates in the Studio UI.
2. **Scanned PDF OCR Fallback**: Automatically rasterize image-only PDFs and extract text/menus via multimodal vision when selectable text is empty.
3. **Owner Authentication & Workspace Teams**: Add Laravel authentication so multiple business owners can manage private projects and custom domains.
4. **Built-in Lead / Inquiry Form & Analytics**: Add an optional verified contact form on `/s/{slug}` storing customer inquiries and page view counts in MySQL.
5. **Static Export (ZIP / GitHub Pages)**: Allow owners to download a self-contained static HTML/CSS export alongside hosted `/s/{slug}` publishing.
