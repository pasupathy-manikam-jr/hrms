<?php

namespace App\Support\Engagement;

use App\Models\Employee;
use App\Models\Engagement\EngagementCampaign;
use App\Models\Engagement\EngagementElement;
use App\Models\Engagement\EngagementResponse;
use App\Models\Engagement\EngagementTier;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A campaign's results. A score is the favourable share of answers (Agree or Strongly Agree, after flipping
 * reverse-scored statements), from 0 to 1. Only aggregates leave this class, and nothing is reported for a
 * group smaller than the campaign's min_group_size, so no answer can be traced back to a person.
 */
class EngagementReport
{
    /** Breakdown dimension => [response column, lookup table or null for a plain value]. */
    public const DIMENSIONS = [
        // Imported responses have the department as typed instead of an id.
        'department' => ['department_id', 'departments', 'department_name'],
        'designation' => ['designation_id', 'designations'],
        'branch' => ['branch_id', 'branches'],
        'gender' => ['gender', null],
        'age_band' => ['age_band', null],
        'tenure_band' => ['tenure_band', null],
    ];

    /** Fewer respondents than this give correlations and reliability too noisy to report. */
    public const MIN_FOR_STATISTICS = 10;

    /** A factor correlating at least this strongly with overall engagement is a key driver. */
    public const KEY_DRIVER = 0.5;

    private const RATING = 'case when engagement_statements.reverse_scored = 1 then 5 - engagement_answers.rating else engagement_answers.rating end';

    private const FAVOURABLE = 'case when (case when engagement_statements.reverse_scored = 1 then 5 - engagement_answers.rating else engagement_answers.rating end) >= 3 then 1.0 else 0.0 end';

    public function __construct(private EngagementCampaign $campaign) {}

    /**
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $respondents = $this->campaign->responses()->count();
        $invited = $this->campaign->headcount ?? Employee::query()->where('employee_status', '!=', 'terminated')->count();
        $suppressed = $respondents < $this->campaign->min_group_size;
        $overall = $suppressed ? null : $this->score($this->answers());
        $tiers = EngagementTier::query()->orderByDesc('min_score')->get();
        $elements = $suppressed ? [] : $this->elements($tiers);

        return [
            'respondents' => $respondents,
            'invited' => $invited,
            'response_rate' => $invited > 0 ? round($respondents / $invited, 2) : null,
            'suppressed' => $suppressed,
            'overall' => $overall,
            'employer_of_choice' => $overall === null ? null : self::employerOfChoice(self::tierFor($overall, $tiers)),
            'elements' => $elements,
            'strengths' => array_values(array_filter($elements, fn (array $element) => $element['level'] >= 4)),
            // Lowest tiers first; within a tier, the factors that move engagement most come first.
            'concerns' => $this->concerns($elements),
            'tiers' => $suppressed ? [] : $this->tiers(),
            'statements' => $suppressed ? [] : $this->statements(),
            'comments' => $suppressed ? [] : $this->campaign->responses()->whereNotNull('comment')->inRandomOrder()->pluck('comment')->all(),
        ];
    }

    /**
     * Elements in the two lowest tiers, lowest first; within a tier, the ones that move engagement most first.
     *
     * @param  list<array{level: int, impact: float|null}>  $elements
     * @return list<array{level: int, impact: float|null}>
     */
    private function concerns(array $elements): array
    {
        $concerns = array_values(array_filter($elements, fn (array $element) => $element['level'] <= 2));
        usort($concerns, fn (array $a, array $b) => [$a['level'], $b['impact'] ?? 0] <=> [$b['level'], $a['impact'] ?? 0]);

        return $concerns;
    }

    /**
     * The Employer of Choice verdict for the overall tier: Engaged or Champion is one, Steady is close.
     */
    private static function employerOfChoice(?EngagementTier $tier): string
    {
        return match (true) {
            ($tier->level ?? 0) >= 4 => 'Employer of Choice',
            ($tier->level ?? 0) === 3 => 'Approaching Employer of Choice',
            default => 'Not yet an Employer of Choice',
        };
    }

    /**
     * Scores per group of one dimension; groups below the minimum size are dropped and only counted.
     *
     * @return array{rows: array<int, array<string, mixed>>, hidden: int}
     */
    public function breakdown(string $dimension): array
    {
        [$column, $table] = self::DIMENSIONS[$dimension];
        $fallback = self::DIMENSIONS[$dimension][2] ?? null;
        $group = match (true) {
            $table === null => "engagement_responses.{$column}",
            $fallback === null => "{$table}.name",
            default => "coalesce({$table}.name, engagement_responses.{$fallback})",
        };
        $grouped = fn (Builder $query) => ($table ? $query->leftJoin($table, "{$table}.id", '=', "engagement_responses.{$column}") : $query)
            ->groupByRaw($group);

        $sizes = $grouped(DB::table('engagement_responses')->where('engagement_responses.engagement_campaign_id', $this->campaign->id))
            ->selectRaw("{$group} as grp, count(*) as total")->pluck('total', 'grp');
        $shown = $sizes->filter(fn ($total) => $total >= $this->campaign->min_group_size);

        $overall = $grouped($this->answers())->selectRaw("{$group} as grp, avg(".self::FAVOURABLE.') as score')->pluck('score', 'grp');
        $byElement = $grouped($this->answers()->whereNotNull('engagement_statements.engagement_element_id'))
            ->selectRaw("{$group} as grp, engagement_statements.engagement_element_id as element, avg(".self::FAVOURABLE.') as score')
            ->groupBy('engagement_statements.engagement_element_id')
            ->get()->groupBy('grp');

        $rows = $shown->keys()->map(fn ($key) => [
            'label' => $key === '' ? __('Not recorded') : ($table ? (string) $key : ucfirst((string) $key)),
            'respondents' => (int) $shown[$key],
            'overall' => round((float) $overall[$key], 2),
            'elements' => collect($byElement[$key] ?? [])->mapWithKeys(fn ($row) => [(int) $row->element => round((float) $row->score, 2)])->all(),
        ]);

        $order = match ($dimension) {
            'age_band' => EngagementResponse::AGE_BANDS,
            'tenure_band' => EngagementResponse::TENURE_BANDS,
            default => null,
        };
        $rows = $order
            ? $rows->sortBy(fn ($row) => array_search($row['label'], $order, true) === false ? 99 : array_search($row['label'], $order, true))
            : $rows->sortBy('label');

        return ['rows' => $rows->values()->all(), 'hidden' => $sizes->count() - $shown->count()];
    }

    /**
     * Each element's score and tier, how strongly it moves overall engagement (impact) and how consistently
     * its statements are answered (reliability); the last two need MIN_FOR_STATISTICS respondents.
     *
     * @param  Collection<int, EngagementTier>  $tiersHighestFirst
     * @return list<array{id: int, name: string, score: float, level: int, tier: string|null, action: string|null, impact: float|null, reliability: float|null}>
     */
    private function elements(Collection $tiersHighestFirst): array
    {
        $scores = $this->answers()
            ->selectRaw('engagement_statements.engagement_element_id as element, avg('.self::FAVOURABLE.') as score')
            ->whereNotNull('engagement_statements.engagement_element_id')
            ->groupBy('engagement_statements.engagement_element_id')
            ->pluck('score', 'element');
        [$impact, $reliability] = $this->statistics();

        return array_values(EngagementElement::query()->orderBy('sort_order')->orderBy('id')->get()
            ->filter(fn (EngagementElement $element) => $scores->has($element->id))
            ->map(function (EngagementElement $element) use ($scores, $tiersHighestFirst, $impact, $reliability) {
                $score = round((float) $scores[$element->id], 2);
                $tier = self::tierFor($score, $tiersHighestFirst);

                return [
                    'id' => $element->id,
                    'name' => $element->name,
                    'score' => $score,
                    'level' => $tier->level ?? 0,
                    'tier' => $tier?->name,
                    'action' => $tier?->action,
                    'impact' => $impact[$element->id] ?? null,
                    'reliability' => $reliability[$element->id] ?? null,
                ];
            })->all());
    }

    /**
     * Per element: the correlation between respondents' ratings of it and of the overall engagement statements
     * (key driver analysis), and Cronbach's alpha over its statements (do they measure one factor?).
     *
     * @return array{0: array<int, float>, 1: array<int, float>} element id => impact, element id => alpha
     */
    private function statistics(): array
    {
        $answers = $this->answers()
            ->selectRaw('engagement_answers.engagement_response_id as response, engagement_statements.id as statement, engagement_statements.engagement_element_id as element, '.self::RATING.' as rating')
            ->get();
        $responses = $answers->groupBy('response');

        if ($responses->count() < self::MIN_FOR_STATISTICS) {
            return [[], []];
        }

        $outcome = $responses->map(fn (Collection $rows) => $rows->whereNull('element')->avg('rating'));
        $impact = [];
        $reliability = [];

        foreach ($answers->whereNotNull('element')->groupBy('element') as $element => $rows) {
            $byResponse = $rows->groupBy('response');
            $paired = $byResponse->filter(fn ($rows, $response) => $outcome[$response] !== null);
            $correlation = self::correlation(
                $paired->map(fn (Collection $rows) => (float) $rows->avg('rating'))->values()->all(),
                $paired->keys()->map(fn ($response) => (float) $outcome[$response])->all(),
            );

            if ($correlation !== null) {
                $impact[(int) $element] = round($correlation, 2);
            }

            $statements = $rows->pluck('statement')->unique()->values();
            $complete = $byResponse->filter(fn (Collection $rows) => $rows->count() === $statements->count());
            $alpha = self::cronbachAlpha($statements->map(fn ($statement) => $complete->map(fn (Collection $rows) => (float) $rows->firstWhere('statement', $statement)->rating)->values()->all())->all());

            if ($alpha !== null) {
                $reliability[(int) $element] = round($alpha, 2);
            }
        }

        return [$impact, $reliability];
    }

    /**
     * Pearson's r, or null when either side doesn't vary.
     *
     * @param  array<int, float>  $x
     * @param  array<int, float>  $y  paired with $x by position
     */
    public static function correlation(array $x, array $y): ?float
    {
        [$x, $y] = [array_values($x), array_values($y)];
        $n = count($x);

        if ($n < 3) {
            return null;
        }

        $meanX = array_sum($x) / $n;
        $meanY = array_sum($y) / $n;
        $covariance = $varianceX = $varianceY = 0.0;

        foreach ($x as $i => $value) {
            $covariance += ($value - $meanX) * ($y[$i] - $meanY);
            $varianceX += ($value - $meanX) ** 2;
            $varianceY += ($y[$i] - $meanY) ** 2;
        }

        return $varianceX > 0 && $varianceY > 0 ? $covariance / sqrt($varianceX * $varianceY) : null;
    }

    /**
     * Cronbach's alpha for items answered by the same respondents (one list of ratings per item), or null for
     * fewer than two items or no variation in the totals.
     *
     * @param  array<int, array<int, float>>  $items  respondents in the same order in each
     */
    public static function cronbachAlpha(array $items): ?float
    {
        $items = array_values(array_map(array_values(...), $items));
        $k = count($items);

        if ($k < 2 || count($items[0]) < 3) {
            return null;
        }

        $variance = function (array $values): float {
            $mean = array_sum($values) / count($values);

            return array_sum(array_map(fn ($value) => ($value - $mean) ** 2, $values)) / (count($values) - 1);
        };
        $totals = array_map(fn (...$ratings) => array_sum($ratings), ...$items);
        $totalVariance = $variance($totals);

        return $totalVariance > 0 ? $k / ($k - 1) * (1 - array_sum(array_map($variance, $items)) / $totalVariance) : null;
    }

    /**
     * How many respondents fall in each tier, by their own overall score.
     *
     * @return array<int, array<string, mixed>>
     */
    private function tiers(): array
    {
        $scores = $this->answers()->selectRaw('engagement_answers.engagement_response_id as response, avg('.self::FAVOURABLE.') as score')
            ->groupBy('engagement_answers.engagement_response_id')->pluck('score');
        $tiers = EngagementTier::query()->orderByDesc('min_score')->get();
        $counts = $scores->countBy(fn ($score) => self::tierFor(round((float) $score, 2), $tiers)->level ?? 0);

        return $tiers->map(fn (EngagementTier $tier) => [
            ...$tier->only('level', 'name', 'min_score', 'need', 'profile', 'action'),
            'count' => $counts[$tier->level] ?? 0,
            'share' => $scores->count() > 0 ? round(($counts[$tier->level] ?? 0) / $scores->count(), 2) : 0,
        ])->values()->all();
    }

    /**
     * @param  Collection<int, EngagementTier>  $tiersHighestFirst
     */
    public static function tierFor(float $score, Collection $tiersHighestFirst): ?EngagementTier
    {
        return $tiersHighestFirst->first(fn (EngagementTier $tier) => $score >= (float) $tier->min_score);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function statements(): array
    {
        return $this->answers()
            ->leftJoin('engagement_elements', 'engagement_elements.id', '=', 'engagement_statements.engagement_element_id')
            ->selectRaw('engagement_statements.id, engagement_statements.text, engagement_elements.name as element, avg('.self::FAVOURABLE.') as score')
            ->groupBy('engagement_statements.id', 'engagement_statements.text', 'engagement_elements.name')
            ->orderBy('score')
            ->get()
            ->map(fn ($row) => ['id' => (int) $row->id, 'text' => $row->text, 'element' => $row->element, 'score' => round((float) $row->score, 2)])
            ->all();
    }

    private function score(Builder $answers): ?float
    {
        $score = $answers->selectRaw('avg('.self::FAVOURABLE.') as score')->value('score');

        return $score === null ? null : round((float) $score, 2);
    }

    /**
     * This campaign's answers joined to their statement and response.
     */
    private function answers(): Builder
    {
        return DB::table('engagement_answers')
            ->join('engagement_responses', 'engagement_responses.id', '=', 'engagement_answers.engagement_response_id')
            ->join('engagement_statements', 'engagement_statements.id', '=', 'engagement_answers.engagement_statement_id')
            ->where('engagement_responses.engagement_campaign_id', $this->campaign->id);
    }
}
