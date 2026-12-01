@php
    $percent = fn (?float $score) => $score === null ? '—' : round($score * 100).'%';
    $tone = fn (float $score) => $score >= 0.81 ? '#047857' : ($score >= 0.66 ? '#4d7c0f' : ($score >= 0.51 ? '#b45309' : '#b91c1c'));
    $overallTier = $summary['overall'] === null ? null : collect($summary['tiers'])->first(fn ($tier) => $summary['overall'] >= (float) $tier['min_score']);
    $drivers = collect($summary['elements'])->whereNotNull('impact')->sortByDesc('impact')->values();
    $keyDriver = \App\Support\Engagement\EngagementReport::KEY_DRIVER;
@endphp
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $campaign->name }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #111; }
        h1 { font-size: 18px; margin: 0 0 2px; }
        h2 { font-size: 12px; background: #e5e7eb; padding: 4px 6px; margin: 16px 0 6px; }
        .muted { color: #555; }
        table { width: 100%; border-collapse: collapse; }
        .lines td, .lines th { padding: 4px 6px; border-bottom: 1px solid #e5e7eb; text-align: left; vertical-align: top; }
        .lines th { font-size: 9px; color: #555; }
        .num { text-align: right; white-space: nowrap; }
        .facts td { width: 25%; padding: 8px; background: #f3f4f6; border: 2px solid #fff; }
        .facts .big { font-size: 16px; font-weight: bold; }
        .verdict { margin-top: 10px; padding: 10px; background: #eef2ff; font-size: 13px; font-weight: bold; }
        .bar { height: 6px; background: #e5e7eb; }
        .bar div { height: 6px; }
        ul { margin: 0; padding-left: 14px; }
        li { margin-bottom: 4px; }
        .quote { border-left: 3px solid #c7d2fe; padding: 2px 8px; margin-bottom: 6px; font-style: italic; }
    </style>
</head>
<body>
    <h1>{{ $campaign->name }}</h1>
    <div class="muted">{{ __('Employee Engagement Survey report') }} · {{ now()->format('j M Y') }}</div>
    @if ($campaign->description)
        <p>{{ $campaign->description }}</p>
    @endif

    <table class="facts" style="margin-top: 10px;">
        <tr>
            <td>{{ __('Respondents') }}<div class="big">{{ $summary['respondents'] }}</div>{{ __('of :count surveyed', ['count' => $summary['invited']]) }}</td>
            <td>{{ __('Response Rate') }}<div class="big">{{ $percent($summary['response_rate']) }}</div></td>
            <td>{{ __('Engagement Score') }}<div class="big">{{ $percent($summary['overall']) }}</div>{{ __('Favourable answers overall') }}</td>
            <td>{{ __('Overall Tier') }}<div class="big">{{ $overallTier['name'] ?? '—' }}</div>{{ $overallTier['need'] ?? '' }}</td>
        </tr>
    </table>

    @if ($summary['suppressed'])
        <p>{{ __('Results appear once at least :count employees have answered, so no one can be identified.', ['count' => $campaign->min_group_size]) }}</p>
    @else
        <h2>{{ __('Employer of Choice assessment') }}</h2>
        <div class="verdict">{{ __($summary['employer_of_choice']) }}</div>
        <p>{{ $overallTier['profile'] ?? '' }} {{ $overallTier['action'] ?? '' }}</p>
        <table class="lines">
            <tr><th>{{ __('Tier') }}</th><th>{{ __('Need') }}</th><th class="num">{{ __('Employees') }}</th><th class="num">{{ __('Share') }}</th></tr>
            @foreach ($summary['tiers'] as $tier)
                <tr><td>{{ $tier['name'] }}</td><td>{{ $tier['need'] }}</td><td class="num">{{ $tier['count'] }}</td><td class="num">{{ $percent($tier['share']) }}</td></tr>
            @endforeach
        </table>

        <h2>{{ __('Score by engagement factor') }}</h2>
        <table class="lines">
            <tr><th>{{ __('Factor') }}</th><th style="width: 35%;"></th><th class="num">{{ __('Score') }}</th><th>{{ __('Tier') }}</th><th class="num">{{ __('Reliability') }}</th></tr>
            @foreach ($summary['elements'] as $element)
                <tr>
                    <td>{{ $element['name'] }}</td>
                    <td><div class="bar"><div style="width: {{ $element['score'] * 100 }}%; background: {{ $tone($element['score']) }};"></div></div></td>
                    <td class="num" style="color: {{ $tone($element['score']) }}; font-weight: bold;">{{ $percent($element['score']) }}</td>
                    <td>{{ $element['tier'] }}</td>
                    <td class="num">{{ $element['reliability'] ?? '—' }}</td>
                </tr>
            @endforeach
        </table>
        <p class="muted">{{ __('Reliability is Cronbach\'s alpha over the factor\'s statements: 0.70 or more means they consistently measure one factor.') }}</p>

        <h2>{{ __('Strengths and weaknesses') }}</h2>
        <table>
            <tr>
                <td style="width: 50%; vertical-align: top; padding-right: 8px;">
                    <strong>{{ __('Strengths') }}</strong>
                    <ul>
                        @forelse ($summary['strengths'] as $element)
                            <li>{{ $element['name'] }} ({{ $percent($element['score']) }})</li>
                        @empty
                            <li class="muted">{{ __('No factor reaches the Engaged tier yet.') }}</li>
                        @endforelse
                        @foreach (array_slice(array_reverse($summary['statements']), 0, 3) as $statement)
                            <li>{{ $statement['text'] }} ({{ $percent($statement['score']) }})</li>
                        @endforeach
                    </ul>
                </td>
                <td style="width: 50%; vertical-align: top;">
                    <strong>{{ __('Weaknesses') }}</strong>
                    <ul>
                        @foreach (array_slice($summary['statements'], 0, 5) as $statement)
                            <li>{{ $statement['text'] }} ({{ $percent($statement['score']) }})</li>
                        @endforeach
                    </ul>
                </td>
            </tr>
        </table>

        <h2>{{ __('Key engagement drivers') }}</h2>
        @if ($drivers->isEmpty())
            <p class="muted">{{ __('Needs at least :count respondents and the overall engagement statements in the questionnaire.', ['count' => \App\Support\Engagement\EngagementReport::MIN_FOR_STATISTICS]) }}</p>
        @else
            <table class="lines">
                <tr><th>{{ __('Factor') }}</th><th class="num">{{ __('Impact on engagement') }}</th><th class="num">{{ __('Score') }}</th><th></th></tr>
                @foreach ($drivers as $element)
                    <tr>
                        <td>{{ $element['name'] }}</td>
                        <td class="num">{{ number_format($element['impact'], 2) }}</td>
                        <td class="num">{{ $percent($element['score']) }}</td>
                        <td>{{ $element['impact'] >= $keyDriver ? __('Key driver') : '' }}</td>
                    </tr>
                @endforeach
            </table>
            <p class="muted">{{ __('Impact is the correlation between how people rate the factor and how engaged they are overall (−1 to 1).') }}</p>
        @endif

        <h2>{{ __('Areas of concern') }}</h2>
        @forelse ($summary['concerns'] as $element)
            <p><strong>{{ $element['name'] }}</strong> · {{ $percent($element['score']) }} · {{ $element['tier'] }}@if (($element['impact'] ?? 0) >= $keyDriver) · {{ __('Key driver') }}@endif</p>
        @empty
            <p class="muted">{{ __('No factor falls in the Wavering or Disengaged tiers.') }}</p>
        @endforelse

        <h2>{{ __('Recommended actions') }}</h2>
        <ul>
            @if ($overallTier)
                <li><strong>{{ __('Overall') }}:</strong> {{ $overallTier['action'] }}</li>
            @endif
            @foreach ($summary['concerns'] as $element)
                <li><strong>{{ $element['name'] }}:</strong> {{ $element['action'] }}
                    @if (($element['impact'] ?? 0) >= $keyDriver)
                        {{ __('A key driver: improving it should lift overall engagement most.') }}
                    @endif
                </li>
            @endforeach
            @foreach ($summary['strengths'] as $element)
                <li><strong>{{ $element['name'] }}:</strong> {{ $element['action'] }}</li>
            @endforeach
        </ul>

        <h2>{{ __('Employee voice') }}</h2>
        @forelse ($summary['comments'] as $comment)
            <div class="quote">{{ $comment }}</div>
        @empty
            <p class="muted">{{ __('No comments were left.') }}</p>
        @endforelse
    @endif
</body>
</html>
