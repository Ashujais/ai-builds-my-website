<?php

namespace App\Services\Reconciliation;

use App\Models\Clarification;
use App\Models\ExtractedFact;
use App\Models\Project;
use App\Services\Extraction\FactExtractionService;
use Illuminate\Support\Collection;

class FactReconciliationService
{
    /**
     * Canonical single-valued fields checked for cross-source disagreement.
     *
     * @var array<string, string>
     */
    private const CONFLICT_CHECK_KEYS = [
        'phone' => 'Phone Number',
        'email' => 'Email Address',
        'address' => 'Street Address',
        'hours' => 'Opening Hours',
        'website' => 'Official Website',
        'business_name' => 'Business Name',
    ];

    public function __construct(
        private readonly FactExtractionService $factExtractor,
    ) {}

    /**
     * Reconcile candidate businesses, cross-source conflicts, and missing essential facts.
     *
     * @param  array<int, array<string, mixed>>  $searchCandidates
     * @return array{has_blocking: bool, verified_profile: array<string, mixed>}
     */
    public function reconcile(Project $project, array $searchCandidates = []): array
    {
        // 1. Disambiguate if web search found several distinct businesses matching the name
        $this->evaluateBusinessDisambiguation($project, $searchCandidates);

        // 2. Detect cross-source disagreements only once business identity isn't ambiguous
        $hasOpenDisambiguation = $project->clarifications()
            ->where('type', 'business_disambiguation')
            ->where('status', 'open')
            ->exists();

        if (! $hasOpenDisambiguation) {
            $this->evaluateFactConflicts($project);
        }

        // 3. Build verified profile from non-conflicted / user-confirmed facts
        $verifiedProfile = $this->buildVerifiedProfile($project);
        $project->verified_profile = $verifiedProfile;

        // 4. Ask user about missing essential fields (non-blocking)
        $this->evaluateMissingFacts($project, $verifiedProfile);

        // 5. Update project status cleanly
        $hasBlocking = $project->hasBlockingClarifications();
        if ($hasBlocking) {
            if ($project->status !== 'published') {
                $project->status = 'needs_clarification';
            }
        } elseif ($project->status === 'needs_clarification' || $project->status === 'ingesting') {
            $project->status = 'draft';
        }

        // Sync confirmed business name & city back onto Project if missing
        if (empty($project->business_name) && ! empty($verifiedProfile['business_name']['value'])) {
            $project->business_name = (string) $verifiedProfile['business_name']['value'];
        }
        if (empty($project->city) && ! empty($verifiedProfile['city']['value'])) {
            $project->city = (string) $verifiedProfile['city']['value'];
        }

        $project->save();

        return [
            'has_blocking' => $hasBlocking,
            'verified_profile' => $verifiedProfile,
        ];
    }

    /**
     * Resolve a clarification submitted by the user and re-reconcile facts.
     *
     * @param  array<string, mixed>  $payload
     */
    public function resolveClarification(Project $project, Clarification $clarification, array $payload): void
    {
        if ($clarification->type === 'business_disambiguation') {
            $chosenCandidateId = (string) ($payload['choice'] ?? 'none');
            $searchSourceTypes = ['web_search', 'osm_directory'];

            if ($chosenCandidateId === 'none') {
                $project->sources()->whereIn('source_type', $searchSourceTypes)->update(['is_selected' => false]);
            } else {
                $sources = $project->sources()->whereIn('source_type', $searchSourceTypes)->get();
                foreach ($sources as $source) {
                    $candidateId = data_get($source->extracted_payload, 'candidate_id');
                    $source->is_selected = ($candidateId === $chosenCandidateId);
                    $source->save();
                }

                // Store chosen candidate's business name/city if helpful
                $options = is_array($clarification->options) ? $clarification->options : [];
                foreach ($options as $opt) {
                    if (($opt['candidate_id'] ?? null) === $chosenCandidateId && ! empty($opt['name'])) {
                        $project->business_name = $project->business_name ?: (string) $opt['name'];
                        if (! empty($opt['city']) && empty($project->city)) {
                            $project->city = (string) $opt['city'];
                        }
                        $project->save();
                        break;
                    }
                }
            }

            $clarification->update([
                'status' => 'resolved',
                'resolution' => ['choice' => $chosenCandidateId],
                'resolved_at' => now(),
            ]);

            // Re-extract facts using only the confirmed sources
            $this->factExtractor->extractForProject($project);
            $this->reconcile($project, []);

            return;
        }

        if ($clarification->type === 'fact_conflict') {
            $factKey = (string) $clarification->fact_key;
            $choice = (string) ($payload['choice'] ?? '');
            $customValue = trim((string) ($payload['custom_value'] ?? ''));
            $selectedValue = $choice === '__custom__' ? $customValue : $choice;

            if ($choice === '__omit__') {
                $project->facts()
                    ->where('fact_key', $factKey)
                    ->update(['status' => 'rejected']);

                $clarification->update([
                    'status' => 'dismissed',
                    'resolution' => ['omitted' => true],
                    'resolved_at' => now(),
                ]);
                $this->reconcile($project, []);

                return;
            }

            if ($selectedValue === '') {
                return;
            }

            $selectedNorm = $this->factExtractor->normalizeFactValue($factKey, $selectedValue);
            $facts = $project->facts()->where('fact_key', $factKey)->get();
            $matchedExisting = false;

            foreach ($facts as $fact) {
                if ($fact->normalized_value === $selectedNorm) {
                    $fact->status = 'user_confirmed';
                    $fact->save();
                    $matchedExisting = true;
                } else {
                    $fact->status = 'rejected';
                    $fact->save();
                }
            }

            if (! $matchedExisting) {
                ExtractedFact::create([
                    'project_id' => $project->id,
                    'project_source_id' => null,
                    'fact_key' => $factKey,
                    'fact_value' => $selectedValue,
                    'normalized_value' => mb_substr($selectedNorm, 0, 250),
                    'source_label' => 'Owner Confirmed',
                    'source_quote' => 'Entered during conflict resolution',
                    'confidence' => 1.0,
                    'status' => 'user_confirmed',
                ]);
            }

            $clarification->update([
                'status' => 'resolved',
                'resolution' => ['value' => $selectedValue],
                'resolved_at' => now(),
            ]);

            $this->reconcile($project, []);

            return;
        }

        if ($clarification->type === 'missing_fact') {
            $action = (string) ($payload['choice'] ?? 'save');
            $customValue = trim((string) ($payload['custom_value'] ?? ''));

            if ($action === '__omit__' || $customValue === '') {
                $clarification->update([
                    'status' => 'dismissed',
                    'resolution' => ['omitted' => true],
                    'resolved_at' => now(),
                ]);
                $this->reconcile($project, []);

                return;
            }

            $factKey = (string) $clarification->fact_key;
            $norm = $this->factExtractor->normalizeFactValue($factKey, $customValue);

            ExtractedFact::create([
                'project_id' => $project->id,
                'project_source_id' => null,
                'fact_key' => $factKey,
                'fact_value' => $customValue,
                'normalized_value' => mb_substr($norm, 0, 250),
                'source_label' => 'Owner Confirmed',
                'source_quote' => 'Added in studio verification',
                'confidence' => 1.0,
                'status' => 'user_confirmed',
            ]);

            $clarification->update([
                'status' => 'resolved',
                'resolution' => ['value' => $customValue],
                'resolved_at' => now(),
            ]);

            $this->reconcile($project, []);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $searchCandidates
     */
    private function evaluateBusinessDisambiguation(Project $project, array $searchCandidates): void
    {
        if (count($searchCandidates) < 2) {
            return;
        }

        $alreadyResolved = $project->clarifications()
            ->where('type', 'business_disambiguation')
            ->whereIn('status', ['resolved', 'dismissed'])
            ->exists();

        if ($alreadyResolved) {
            return;
        }

        // Only trigger disambiguation if candidates have meaningfully distinct identities (addresses/websites/phones)
        $distinct = [];
        $signatures = [];
        foreach ($searchCandidates as $cand) {
            $sig = strtolower(trim(($cand['address'] ?? '').'|'.($cand['website'] ?? '').'|'.($cand['phone'] ?? '').'|'.($cand['name'] ?? '')));
            if ($sig === '|||') {
                continue;
            }
            if (! isset($signatures[$sig])) {
                $signatures[$sig] = true;
                $distinct[] = $cand;
            }
        }

        // Ensure at least 2 candidates differ in address or phone or domain
        if (count($distinct) < 2) {
            return;
        }

        $hasDifferentAddressesOrDomains = false;
        $first = $distinct[0];
        foreach (array_slice($distinct, 1) as $other) {
            $addrA = strtolower((string) ($first['address'] ?? ''));
            $addrB = strtolower((string) ($other['address'] ?? ''));
            $hostA = ! empty($first['website']) ? strtolower((string) parse_url((string) $first['website'], PHP_URL_HOST)) : '';
            $hostB = ! empty($other['website']) ? strtolower((string) parse_url((string) $other['website'], PHP_URL_HOST)) : '';

            if (($addrA !== '' && $addrB !== '' && $addrA !== $addrB) || ($hostA !== '' && $hostB !== '' && $hostA !== $hostB)) {
                $hasDifferentAddressesOrDomains = true;
                break;
            }
        }

        if (! $hasDifferentAddressesOrDomains) {
            return;
        }

        $project->clarifications()->where('type', 'business_disambiguation')->where('status', 'open')->delete();

        Clarification::create([
            'project_id' => $project->id,
            'type' => 'business_disambiguation',
            'fact_key' => 'business_identity',
            'question' => 'Multiple businesses match "'.($project->business_name ?: 'this name').'". Which one is yours?',
            'helper_text' => 'We never guess when multiple listings exist. Select your exact location so we only use facts from the right business.',
            'options' => array_slice($distinct, 0, 5),
            'status' => 'open',
        ]);
    }

    private function evaluateFactConflicts(Project $project): void
    {
        // Close previous open conflicts to recompute cleanly from current active facts
        $project->clarifications()
            ->where('type', 'fact_conflict')
            ->where('status', 'open')
            ->delete();

        foreach (self::CONFLICT_CHECK_KEYS as $factKey => $label) {
            /** @var Collection<int, ExtractedFact> $facts */
            $facts = $project->facts()
                ->where('fact_key', $factKey)
                ->where('status', '!=', 'rejected')
                ->get();

            if ($facts->isEmpty()) {
                continue;
            }

            // If user already confirmed a value for this key, honor it without conflict
            if ($facts->contains(fn (ExtractedFact $f) => $f->status === 'user_confirmed')) {
                continue;
            }

            // Group by normalized value
            $grouped = $facts->groupBy('normalized_value');
            if ($grouped->count() < 2) {
                continue;
            }

            // For business_name or address, skip compatible prefix/substring variants
            if ($factKey === 'business_name' && $this->areBusinessNamesCompatible($grouped->keys()->all())) {
                continue;
            }
            if ($factKey === 'address' && $this->areBusinessNamesCompatible($grouped->keys()->all())) {
                continue;
            }

            // Mark all competing facts as conflicted so they aren't silently published
            $project->facts()
                ->where('fact_key', $factKey)
                ->where('status', '!=', 'rejected')
                ->update(['status' => 'conflicted']);

            $options = [];
            foreach ($grouped as $normKey => $group) {
                /** @var ExtractedFact $representative */
                $representative = $group->sortByDesc('confidence')->first();
                $options[] = [
                    'value' => $representative->fact_value,
                    'normalized' => (string) $normKey,
                    'sources' => $group->pluck('source_label')->unique()->values()->all(),
                    'quotes' => $group->pluck('source_quote')->filter()->unique()->values()->all(),
                ];
            }

            Clarification::create([
                'project_id' => $project->id,
                'type' => 'fact_conflict',
                'fact_key' => $factKey,
                'question' => "Sources disagree on your {$label}. Which value should we show?",
                'helper_text' => 'Multiple submitted files or web sources list different values. Confirm the right one (or enter a new value) so we never publish wrong info.',
                'options' => $options,
                'status' => 'open',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $verifiedProfile
     */
    private function evaluateMissingFacts(Project $project, array $verifiedProfile): void
    {
        $existingOpenOrHandled = $project->clarifications()
            ->where('type', 'missing_fact')
            ->pluck('status', 'fact_key')
            ->all();

        $essentialPrompts = [
            'phone' => [
                'check' => empty($verifiedProfile['phone']) && empty($verifiedProfile['email']),
                'question' => 'No phone number or email was found in your sources.',
                'helper' => 'Add a verified phone number (or skip to leave contact info off the website).',
            ],
            'hours' => [
                'check' => empty($verifiedProfile['hours']),
                'question' => 'Opening hours were not found in your files or links.',
                'helper' => 'Enter your business hours (e.g. Mon–Sat 8am–6pm) or omit the hours block.',
            ],
            'address' => [
                'check' => empty($verifiedProfile['address']),
                'question' => 'No street address was verified for your business.',
                'helper' => 'Add your street address if customers visit you, or omit for online/mobile businesses.',
            ],
        ];

        foreach ($essentialPrompts as $key => $cfg) {
            // Skip if currently conflicted (that's handled by fact_conflict)
            $hasOpenConflict = $project->clarifications()
                ->where('type', 'fact_conflict')
                ->where('fact_key', $key)
                ->where('status', 'open')
                ->exists();

            if ($hasOpenConflict) {
                continue;
            }

            if (! $cfg['check']) {
                // Close any open missing_fact prompt if now filled
                $project->clarifications()
                    ->where('type', 'missing_fact')
                    ->where('fact_key', $key)
                    ->where('status', 'open')
                    ->update(['status' => 'resolved', 'resolved_at' => now()]);

                continue;
            }

            if (isset($existingOpenOrHandled[$key])) {
                continue;
            }

            Clarification::create([
                'project_id' => $project->id,
                'type' => 'missing_fact',
                'fact_key' => $key,
                'question' => $cfg['question'],
                'helper_text' => $cfg['helper'],
                'options' => [],
                'status' => 'open',
            ]);
        }
    }

    /**
     * Build a structured, provenance-annotated profile of ONLY verified / non-conflicted facts.
     *
     * @return array<string, mixed>
     */
    public function buildVerifiedProfile(Project $project): array
    {
        $facts = $project->facts()
            ->whereIn('status', ['verified', 'user_confirmed'])
            ->get();

        $pickBest = function (string $key) use ($facts): ?array {
            $matching = $facts->where('fact_key', $key);
            if ($matching->isEmpty()) {
                return null;
            }
            $confirmed = $matching->where('status', 'user_confirmed')->first();
            $best = $confirmed ?: $matching->sortByDesc('confidence')->first();

            return [
                'value' => $best->fact_value,
                'sources' => $matching->pluck('source_label')->unique()->values()->all(),
                'confirmed_by_user' => $best->status === 'user_confirmed',
            ];
        };

        $services = [];
        $seenServices = [];
        foreach ($facts->where('fact_key', 'service_item') as $svcFact) {
            $structured = is_array($svcFact->structured_value) ? $svcFact->structured_value : [];
            $name = trim((string) ($structured['name'] ?? $svcFact->fact_value));
            $price = trim((string) ($structured['price'] ?? ''));
            $dedupeKey = strtolower($name.'|'.$price);
            if ($name === '' || isset($seenServices[$dedupeKey])) {
                continue;
            }
            $seenServices[$dedupeKey] = true;
            $services[] = [
                'category' => trim((string) ($structured['category'] ?? 'General')) ?: 'General',
                'name' => $name,
                'price' => $price,
                'description' => trim((string) ($structured['description'] ?? '')),
                'source' => $svcFact->source_label,
            ];
        }

        $socialLinks = [];
        $seenLinks = [];
        foreach ($facts->where('fact_key', 'social_link') as $linkFact) {
            $url = $linkFact->fact_value;
            if (isset($seenLinks[$linkFact->normalized_value])) {
                continue;
            }
            $seenLinks[$linkFact->normalized_value] = true;
            $structured = is_array($linkFact->structured_value) ? $linkFact->structured_value : [];
            $socialLinks[] = [
                'platform' => (string) ($structured['platform'] ?? 'social'),
                'url' => $url,
                'handle' => $structured['handle'] ?? null,
                'source' => $linkFact->source_label,
            ];
        }

        $highlights = $facts->where('fact_key', 'highlight')
            ->unique('normalized_value')
            ->take(6)
            ->map(fn (ExtractedFact $f) => [
                'text' => $f->fact_value,
                'source' => $f->source_label,
            ])
            ->values()
            ->all();

        $descriptions = $facts->where('fact_key', 'description')
            ->sortByDesc(fn (ExtractedFact $f) => ($f->status === 'user_confirmed' ? 10 : 0) + $f->confidence)
            ->values();

        // Scrub any rejected conflicted values (e.g., an outdated phone number) from prose descriptions
        $rejectedValues = $project->facts()
            ->where('status', 'rejected')
            ->whereIn('fact_key', ['phone', 'email', 'address', 'hours'])
            ->pluck('fact_value')
            ->filter(fn ($v) => is_string($v) && mb_strlen(trim($v)) >= 5)
            ->values()
            ->all();

        $descriptionValue = $descriptions->isNotEmpty() ? (string) $descriptions->first()->fact_value : null;
        if ($descriptionValue !== null && $rejectedValues !== []) {
            $descriptionValue = $this->scrubRejectedValuesFromProse($descriptionValue, $rejectedValues);
        }

        return [
            'business_name' => $pickBest('business_name'),
            'city' => $pickBest('city'),
            'category' => $pickBest('category'),
            'description' => ($descriptionValue !== null && trim($descriptionValue) !== '') ? [
                'value' => $descriptionValue,
                'sources' => $descriptions->pluck('source_label')->unique()->values()->all(),
            ] : null,
            'phone' => $pickBest('phone'),
            'email' => $pickBest('email'),
            'address' => $pickBest('address'),
            'hours' => $pickBest('hours'),
            'website' => $pickBest('website'),
            'google_business_url' => $pickBest('google_business_url'),
            'social_links' => $socialLinks,
            'services' => $services,
            'highlights' => $highlights,
        ];
    }

    /**
     * @param  array<int, int|string>  $normalizedNames
     */
    private function areBusinessNamesCompatible(array $normalizedNames): bool
    {
        $strings = array_values(array_filter(array_map('strval', $normalizedNames)));
        if (count($strings) < 2) {
            return true;
        }
        $shortest = $strings[0];
        foreach ($strings as $s) {
            if (mb_strlen($s) < mb_strlen($shortest)) {
                $shortest = $s;
            }
        }
        foreach ($strings as $s) {
            if (! str_contains($s, $shortest)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Remove sentences containing rejected conflicted values so they never leak into About/Hero copy.
     *
     * @param  array<int, string>  $rejectedValues
     */
    private function scrubRejectedValuesFromProse(string $prose, array $rejectedValues): string
    {
        $sentences = preg_split('/(?<=[.!?])\s+|\r\n|\r|\n/', $prose) ?: [$prose];
        $kept = [];

        foreach ($sentences as $sentence) {
            $containsRejected = false;
            foreach ($rejectedValues as $rejected) {
                if (stripos($sentence, trim($rejected)) !== false) {
                    $containsRejected = true;

                    break;
                }
            }
            if (! $containsRejected && trim($sentence) !== '') {
                $kept[] = trim($sentence);
            }
        }

        return trim(implode(' ', $kept));
    }
}
