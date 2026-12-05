<?php

function chimMemoryCandidateNumber(array $candidate, string $field, float $default): float
{
    $value = $candidate[$field] ?? null;

    return is_numeric($value) ? (float)$value : $default;
}

function chimMemoryCandidateMixedDistance(array $candidate): float
{
    if (isset($candidate['mixed_distance']) && is_numeric($candidate['mixed_distance'])) {
        return (float)$candidate['mixed_distance'];
    }

    $distance = chimMemoryCandidateNumber($candidate, 'distance', INF);
    $keywordRank = chimMemoryCandidateNumber($candidate, 'rank_fts', 0.0);

    return $distance - $keywordRank;
}

function chimSelectBestHybridMemoryCandidate(array $candidates): ?array
{
    $best = null;
    $bestMixedDistance = INF;
    $bestDistance = INF;
    $bestGamets = -INF;
    $bestRowId = -INF;

    foreach ($candidates as $candidate) {
        if (!is_array($candidate)) {
            continue;
        }

        $mixedDistance = chimMemoryCandidateMixedDistance($candidate);
        $distance = chimMemoryCandidateNumber($candidate, 'distance', INF);
        $gamets = chimMemoryCandidateNumber($candidate, 'gamets_truncated', -INF);
        $rowId = chimMemoryCandidateNumber($candidate, 'rowid', -INF);

        $isBetter = $mixedDistance < $bestMixedDistance
            || ($mixedDistance === $bestMixedDistance && $distance < $bestDistance)
            || ($mixedDistance === $bestMixedDistance && $distance === $bestDistance && $gamets > $bestGamets)
            || (
                $mixedDistance === $bestMixedDistance
                && $distance === $bestDistance
                && $gamets === $bestGamets
                && $rowId > $bestRowId
            );

        if (!$isBetter) {
            continue;
        }

        $best = $candidate;
        $bestMixedDistance = $mixedDistance;
        $bestDistance = $distance;
        $bestGamets = $gamets;
        $bestRowId = $rowId;
    }

    if ($best === null) {
        return null;
    }

    $best['mixed_distance'] = $bestMixedDistance;
    $best['distance'] = $bestDistance;
    $best['rank_any'] = 1.4 - $bestMixedDistance;
    $best['rank_all'] = 1.4 - $bestDistance;

    return $best;
}

/** Rank all eligible rows; unavailable signals are excluded and weights renormalized. */
function chimRankMemoryCandidates(array $candidates, array $context): array
{
    require_once __DIR__ . '/twn_identity.php';
    $clamp = static fn($x) => max(0.0, min(1.0, (float)$x));
    $actors = [];
    foreach (['speaker', 'listener'] as $key) {
        foreach (twnIdentityAliases((string)($context[$key] ?? '')) as $name) {
            if (trim($name) !== '') $actors[mb_strtolower(trim($name))] = true;
        }
    }
    $words = static function ($text) {
        preg_match_all('/[\p{L}\p{N}]{3,}/u', mb_strtolower((string)$text), $matches);
        return array_values(array_unique($matches[0]));
    };
    $query = $words($context['query'] ?? '');
    foreach ($candidates as &$row) {
        // pgvector <-> is Euclidean distance; normalized embedding vectors span 0..2.
        $signals = ['semantic' => $clamp(1 - chimMemoryCandidateNumber($row, 'distance', 2) / 2)];
        $people = explode('|', (string)($row['companions'] ?? ''));
        $people[] = $row['memory_speaker'] ?? '';
        $people[] = $row['memory_listener'] ?? '';
        if ($actors) {
            $signals['actor'] = 0.0;
            foreach ($people as $person) if (isset($actors[mb_strtolower(trim($person))])) { $signals['actor'] = 1.0; break; }
        }
        $now = (int)($context['gamets'] ?? 0); $then = (int)($row['gamets_truncated'] ?? 0);
        if ($now > 0 && $then > 0 && $then <= $now) $signals['temporal'] = 1 / (1 + ($now - $then) / 86400);
        if (is_numeric($row['emotion_score'] ?? null)) $signals['emotional'] = $clamp($row['emotion_score']);
        $location = trim((string)($context['location'] ?? ''));
        if ($location !== '' && trim((string)($row['location'] ?? '')) !== '') $signals['location'] = (float)(mb_strtolower($location) === mb_strtolower(trim($row['location'])));
        if ($query) $signals['keyword'] = count(array_intersect($query, $words(($row['tags'] ?? '') . ' ' . ($row['summary'] ?? '')))) / count($query);
        $weights = ['semantic'=>.45,'actor'=>.20,'temporal'=>.10,'emotional'=>.10,'location'=>.05,'keyword'=>.10];
        $sum = 0.0; $weight = 0.0;
        foreach ($signals as $key => $value) { $sum += $weights[$key] * $value; $weight += $weights[$key]; }
        $boost = is_numeric($row['importance'] ?? null) ? .05 * $clamp($row['importance']) : 0.0;
        $row['twn_components'] = $signals;
        $row['twn_importance_boost'] = $boost;
        $row['twn_score'] = $weight ? $sum / $weight + $boost : $boost;
    }
    unset($row);
    usort($candidates, static fn($a, $b) => ($b['twn_score'] <=> $a['twn_score']) ?: ((int)($b['gamets_truncated'] ?? 0) <=> (int)($a['gamets_truncated'] ?? 0)) ?: ((int)($b['rowid'] ?? 0) <=> (int)($a['rowid'] ?? 0)));
    return $candidates;
}
