<x-app-layout>
    <x-slot name="header">
        <div class="page-header">
            <div>
                <p class="eyebrow">Brand workspace</p>
                <h1>Trend intelligence</h1>
                <p class="muted">{{ $brand->name }} · Evidence-led research</p>
            </div>
            <div class="page-tools">
                <a class="button-secondary" href="{{ route('brands.show', $brand) }}">Brand workspace</a>
                <a class="button-secondary" href="{{ route('brands.trends.index', ['brand' => $brand] + request()->query()) }}">Refresh</a>
            </div>
        </div>
    </x-slot>

    @if (session('success'))
        <div class="card panel" role="status" style="margin-bottom:1rem;">{{ session('success') }}</div>
    @endif

    <section class="card panel" style="margin-bottom:1rem;">
        <form method="GET" action="{{ route('brands.trends.index', $brand) }}" style="display:flex;align-items:end;gap:12px;flex-wrap:wrap;">
            <label>
                <span class="label">Brand</span>
                <select aria-label="Select brand" onchange="if(this.value) window.location.href=this.value">
                    @foreach ($brands as $option)
                        <option value="{{ route('brands.trends.index', $option) }}" @selected($option->id === $brand->id)>{{ $option->name }}</option>
                    @endforeach
                </select>
            </label>
            <label>
                <span class="label">Category</span>
                <select name="category">
                    <option value="">All categories</option>
                    @foreach ($categories as $category)
                        <option value="{{ $category }}" @selected(request('category') === $category)>{{ \Illuminate\Support\Str::headline($category) }}</option>
                    @endforeach
                </select>
            </label>
            <label>
                <span class="label">Momentum</span>
                <select name="momentum">
                    <option value="">All classifications</option>
                    @foreach (['emerging', 'growing', 'established', 'declining', 'time_sensitive', 'evergreen'] as $momentum)
                        <option value="{{ $momentum }}" @selected(request('momentum') === $momentum)>{{ \Illuminate\Support\Str::headline($momentum) }}</option>
                    @endforeach
                </select>
            </label>
            <label>
                <span class="label">Minimum relevance</span>
                <input type="number" min="0" max="100" name="min_relevance" value="{{ request('min_relevance') }}">
            </label>
            <label>
                <span class="label">Researched from</span>
                <input type="date" name="from" value="{{ request('from') }}">
            </label>
            <label>
                <span class="label">Researched to</span>
                <input type="date" name="to" value="{{ request('to') }}">
            </label>
            <label>
                <span class="label">Source</span>
                <select name="source">
                    <option value="">All sources</option>
                    @foreach ($sources as $source)
                        <option value="{{ $source['key'] }}" @selected(request('source') === $source['key'])>{{ $source['name'] }}</option>
                    @endforeach
                </select>
            </label>
            <label>
                <span class="label">Geographic market</span>
                <input type="text" name="geographic_market" maxlength="128" value="{{ request('geographic_market') }}" placeholder="Filter by market">
            </label>
            <label>
                <span class="label">Sort</span>
                <select name="sort">
                    <option value="recent" @selected(request('sort', 'recent') === 'recent')>Most recent</option>
                    <option value="relevance" @selected(request('sort') === 'relevance')>Relevance</option>
                    <option value="opportunity" @selected(request('sort') === 'opportunity')>Opportunity</option>
                </select>
            </label>
            <label style="display:flex;align-items:center;gap:.45rem;">
                <input type="checkbox" name="saved" value="1" @checked(request()->boolean('saved'))>
                Saved only
            </label>
            <button type="submit" class="button">Filter</button>
        </form>
    </section>

    <section class="dashboard-grid" aria-label="Trend research overview">
        @foreach ([
            'Discovered topics' => $metrics['topics'],
            'High relevance (75+)' => $metrics['high_relevance'],
            'Emerging / growing' => $metrics['emerging'],
            'Research running' => $metrics['running'],
            'Research queued' => $metrics['queued'] ?? 0,
        ] as $label => $value)
            <article class="card stat-card">
                <span class="label">{{ $label }}</span>
                <div class="value">{{ number_format($value) }}</div>
            </article>
        @endforeach
    </section>

    <section class="content-grid" style="margin-top:1rem;">
        <article class="card panel">
            <h2>Research controls</h2>
            <p class="muted">Research uses configured, permitted sources. Topics are not labelled as trends without source evidence.</p>
            <form method="POST" action="{{ route('brands.trends.research', $brand) }}" class="trend-form">
                @csrf
                <label>
                    <span class="label">Research period</span>
                    <select name="days">
                        <option value="7">Past 7 days</option>
                        <option value="30" selected>Past 30 days</option>
                        <option value="90">Past 90 days</option>
                    </select>
                </label>
                <label>
                    <span class="label">Geographic market</span>
                    <input type="text" name="geographic_market" maxlength="128" value="{{ old('geographic_market', $brand->region) }}" placeholder="Use brand's configured market">
                </label>
                <div>
                    <span class="label">Research categories</span>
                    @foreach ($categoryOptions as $key => $label)
                        <label class="trend-source-choice">
                            <input type="checkbox" name="categories[]" value="{{ $key }}">
                            <span>{{ $label }}</span>
                        </label>
                    @endforeach
                </div>
                <div>
                    <span class="label">Available sources</span>
                    @foreach ($sources as $source)
                        <label class="trend-source-choice">
                            <input type="checkbox" name="sources[]" value="{{ $source['key'] }}" @checked($source['connection_status'] === 'ready') @disabled($source['connection_status'] !== 'ready')>
                            <span>{{ $source['name'] }} · {{ \Illuminate\Support\Str::headline($source['connection_status']) }}</span>
                        </label>
                    @endforeach
                </div>
                <button class="button" type="submit">Start research</button>
            </form>
        </article>

        <article class="card panel">
            <h2>Source status</h2>
            @foreach ($sources as $source)
                @php
                    $latestSourceStatus = collect($lastResearch?->source_status ?? [])->firstWhere('source_key', $source['key']);
                    $limitationMessage = !empty($latestSourceStatus['message'])
                        ? $latestSourceStatus['message']
                        : null;
                    $statusLabel = match ($source['connection_status']) {
                        'ready' => $source['last_successful_research_at'] ? 'Live · Succeeded' : 'Ready (not yet queried)',
                        'configuration_required' => 'Configuration required',
                        'authorization_required' => 'Authorization required',
                        'restricted' => 'Restricted access',
                        'unsupported', 'not_implemented' => 'Unsupported',
                        'error' => 'Failed',
                        default => \Illuminate\Support\Str::headline($source['connection_status']),
                    };
                @endphp
                <div class="line-item">
                    <div>
                        <strong>{{ $source['name'] }}</strong>
                        <div class="muted">
                            @if ($source['last_successful_research_at'])
                                Last successful research {{ \Illuminate\Support\Carbon::parse($source['last_successful_research_at'])->diffForHumans() }}
                            @elseif ($source['connection_status'] === 'restricted')
                                Platform policy or pricing restriction active ($0 policy).
                            @elseif ($source['connection_status'] === 'authorization_required')
                                Requires connected account authorization.
                            @elseif ($source['connection_status'] === 'configuration_required')
                                Awaiting required configuration.
                            @elseif (in_array($source['connection_status'], ['unsupported', 'not_implemented'], true))
                                This connector is unsupported.
                            @else
                                Configured and ready; no successful request recorded yet.
                            @endif
                        </div>
                        <div class="muted" style="font-size:0.82rem;">
                            Config: {{ \Illuminate\Support\Str::headline($source['configuration_status'] ?? 'unknown') }}
                            · Auth: {{ \Illuminate\Support\Str::headline($source['authorization_status'] ?? 'unknown') }}
                            @if ($latestSourceStatus)
                                · Last run: {{ \Illuminate\Support\Str::headline($latestSourceStatus['status'] ?? 'unknown') }}
                                ({{ (int) ($latestSourceStatus['result_count'] ?? 0) }} results{{ isset($latestSourceStatus['duration_ms']) ? ', '.round((float) $latestSourceStatus['duration_ms']).'ms' : '' }}{{ !empty($latestSourceStatus['live_or_mocked']) && $latestSourceStatus['live_or_mocked'] !== 'not_applicable' ? ', '.$latestSourceStatus['live_or_mocked'] : '' }})
                            @endif
                        </div>
                        @if ($source['last_error'])
                            <div class="muted" style="color:#b91c1c;">{{ $source['last_error'] }}</div>
                        @endif
                        @if ($limitationMessage && $limitationMessage !== $source['last_error'])
                            <div class="muted" style="margin-top:0.25rem;">
                                <strong>Notice:</strong> {{ $limitationMessage }}
                            </div>
                        @elseif (! empty($source['limitations']) && $source['connection_status'] !== 'ready')
                            <div class="muted" style="margin-top:0.25rem;">{{ $source['limitations'] }}</div>
                        @endif
                    </div>
                    <span class="badge {{ $source['connection_status'] === 'ready' && $source['last_successful_research_at'] ? 'badge--active' : 'badge--pending' }}">{{ $statusLabel }}</span>
                </div>
            @endforeach
        </article>
    </section>

    <section class="card panel" style="margin-top:1rem;" id="recent-research-panel">
        <div class="trend-section-heading">
            <div>
                <h2>Recent research</h2>
                <p class="muted" id="latest-research-summary">
                    @if ($lastResearch)
                        Last research {{ $lastResearch->created_at->diffForHumans() }} · {{ $lastResearch->statusLabel() }}
                    @else
                        No research has been run for this brand.
                    @endif
                </p>
            </div>
        </div>
        @forelse ($jobs as $job)
            <div class="line-item" data-research-job-id="{{ $job->id }}" data-research-status="{{ $job->status }}">
                <div>
                    <strong>Research #{{ $job->id }}</strong>
                    <div class="muted">
                        Created {{ $job->created_at->format('M j, Y g:i A') }}
                        @if ($job->started_at)
                            · Started {{ $job->started_at->format('g:i A') }}
                        @endif
                        @if ($job->completed_at)
                            · Finished {{ $job->completed_at->format('g:i A') }}
                        @endif
                        · Attempts: {{ $job->attempts ?? 0 }}
                        · Topics: {{ $job->discovered_topic_count ?? 0 }}
                        · {{ count($job->source_status ?? []) }} source statuses
                    </div>
                    @if (! empty($job->provider_summary))
                        <div class="muted" style="font-size:0.85rem;">
                            Providers — Selected: {{ count($job->provider_summary['selected'] ?? []) }},
                            Invoked: {{ count($job->provider_summary['invoked'] ?? []) }},
                            With results: {{ count($job->provider_summary['returned_results'] ?? []) }},
                            Zero results: {{ count($job->provider_summary['zero_results'] ?? []) }},
                            Config required: {{ count($job->provider_summary['configuration_required'] ?? []) }},
                            Failed: {{ count($job->provider_summary['failed'] ?? []) }}
                        </div>
                    @endif
                    @if ($job->error_message)
                        <div class="muted" style="color:#b91c1c;">{{ $job->error_message }}</div>
                    @endif
                </div>
                <span class="badge {{ $job->status === 'completed' ? 'badge--active' : 'badge--pending' }}" data-job-status-label>{{ $job->statusLabel() }}</span>
            </div>
        @empty
            <p class="muted">Research jobs will appear here after you start a run.</p>
        @endforelse
    </section>

    @if ($lastResearch && in_array($lastResearch->status, ['queued', 'running'], true))
        <script>
            (function () {
                const statusUrl = @json(route('brands.trends.status', $brand));
                const runUrl = @json(route('brands.trends.run', [$brand, $lastResearch]));
                const initialStatus = @json($lastResearch->status);
                const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || @json(csrf_token());
                let triggeredRun = false;

                if (initialStatus === 'queued' && !triggeredRun) {
                    triggeredRun = true;
                    fetch(runUrl, {
                        method: 'POST',
                        headers: {
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                        },
                    }).catch(() => {});
                }

                const poll = setInterval(async () => {
                    try {
                        const res = await fetch(statusUrl, { headers: { 'Accept': 'application/json' } });
                        if (!res.ok) return;
                        const data = await res.json();
                        if (!data.job) return;

                        const summaryEl = document.getElementById('latest-research-summary');
                        if (summaryEl && data.job.status_label) {
                            summaryEl.textContent = 'Research #' + data.job.id + ' · ' + data.job.status_label;
                        }

                        if (['completed', 'partial', 'failed'].includes(data.job.status)) {
                            clearInterval(poll);
                            window.location.reload();
                        }
                    } catch (e) {
                        // Ignore transient polling errors
                    }
                }, 3000);
            })();
        </script>
    @endif

    <section class="card panel" style="margin-top:1rem;">
        <h2>Automatic research schedule</h2>
        <p class="muted">Recurring research is off unless you select a frequency. Schedules use the time zone you choose.</p>
        <form method="POST" action="{{ route('brands.trends.preferences', $brand) }}" class="trend-form">
            @csrf
            @method('PUT')
            <label>
                <span class="label">Frequency</span>
                <select name="research_frequency">
                    @foreach (['manual' => 'Manual only', 'daily' => 'Daily', 'weekly' => 'Weekly'] as $key => $label)
                        <option value="{{ $key }}" @selected(($preference?->research_frequency ?? 'manual') === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label>
                <span class="label">Local research time</span>
                <input type="time" name="research_time" value="{{ $preference?->research_time }}">
            </label>
            <label>
                <span class="label">Time zone</span>
                <input type="text" name="timezone" value="{{ $preference?->timezone ?? 'UTC' }}" required>
            </label>
            <button class="button-secondary" type="submit">Save schedule</button>
        </form>
    </section>

    @if (isset($recommendations) && $recommendations->isNotEmpty())
        <section style="margin-top:1.5rem;" aria-label="Brand Content Recommendations">
            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:0.75rem;">
                <div>
                    <h2>AI Brand Content Recommendations</h2>
                    <p class="muted">Actionable content ideas tailored to {{ $brand->name }}'s niche, tone, and audience.</p>
                </div>
                <span class="badge badge--active">{{ $recommendations->count() }} Tailored</span>
            </div>
            <div class="content-grid" style="grid-template-columns: repeat(auto-fill, minmax(320px, 1fr)); gap: 1rem;">
                @foreach ($recommendations as $rec)
                    <article class="card panel" style="display:flex;flex-direction:column;justify-content:space-between;">
                        <div>
                            <div style="display:flex;align-items:center;justify-content:space-between;gap:0.5rem;margin-bottom:0.5rem;">
                                <span class="badge badge--{{ $rec->relevance_classification === 'direct' ? 'active' : 'pending' }}">
                                    {{ \Illuminate\Support\Str::headline($rec->relevance_classification) }} · {{ $rec->score }}%
                                </span>
                                <span class="badge badge--pending">{{ \Illuminate\Support\Str::headline($rec->suggested_format) }}</span>
                            </div>
                            <h3 style="font-size:1.1rem;margin:0.25rem 0 0.5rem;">{{ $rec->topic?->title }}</h3>
                            <div style="background:#f8fafc;padding:0.75rem;border-radius:6px;margin:0.5rem 0;font-size:0.9rem;">
                                <strong>Recommended Angle:</strong>
                                <p style="margin:0.25rem 0 0;">{{ $rec->content_package['recommended_angle'] ?? '' }}</p>
                            </div>
                            @if (!empty($rec->content_package['alternative_hooks']))
                                <details style="margin:0.5rem 0;font-size:0.85rem;">
                                    <summary style="cursor:pointer;font-weight:600;color:#4f46e5;">3 Alternative Hooks</summary>
                                    <ul style="margin:0.4rem 0 0;padding-left:1.2rem;">
                                        @foreach ($rec->content_package['alternative_hooks'] as $hook)
                                            <li style="margin-bottom:0.25rem;">{{ $hook }}</li>
                                        @endforeach
                                    </ul>
                                </details>
                            @endif
                            @if (!empty($rec->explanation['why_it_matters']))
                                <p class="muted" style="font-size:0.85rem;margin:0.5rem 0 0;">
                                    <strong>Why it matters:</strong> {{ $rec->explanation['why_it_matters'] }}
                                </p>
                            @endif
                        </div>
                        <div style="display:flex;align-items:center;justify-content:space-between;gap:0.5rem;margin-top:1rem;padding-top:0.75rem;border-top:1px solid #e2e8f0;flex-wrap:wrap;">
                            <span class="muted" style="font-size:0.8rem;">Status: {{ \Illuminate\Support\Str::headline($rec->status) }}</span>
                            <div style="display:flex;gap:0.4rem;align-items:center;">
                                @if ($rec->promoted_draft_id)
                                    <a href="{{ route('brands.content.show', [$brand, $rec->promoted_draft_id]) }}" class="button" style="font-size:0.8rem;padding:0.25rem 0.6rem;background:#4f46e5;color:#fff;text-decoration:none;border-radius:4px;">View Draft</a>
                                @else
                                    <form method="POST" action="{{ route('brands.trends.recommendations.promote', [$brand, $rec]) }}">
                                        @csrf
                                        <button class="button" type="submit" onclick="this.disabled=true;this.innerText='Creating...';this.form.submit();" style="font-size:0.8rem;padding:0.25rem 0.6rem;background:#4f46e5;color:#fff;border-radius:4px;border:none;cursor:pointer;">Create Draft</button>
                                    </form>
                                @endif
                                @if ($rec->status !== 'saved')
                                    <form method="POST" action="{{ route('brands.trends.recommendations.status', [$brand, $rec]) }}">
                                        @csrf
                                        <input type="hidden" name="status" value="saved">
                                        <button class="button-secondary" type="submit" style="font-size:0.8rem;padding:0.25rem 0.5rem;">Save</button>
                                    </form>
                                @endif
                                @if ($rec->status !== 'dismissed')
                                    <form method="POST" action="{{ route('brands.trends.recommendations.status', [$brand, $rec]) }}">
                                        @csrf
                                        <input type="hidden" name="status" value="dismissed">
                                        <button class="button-secondary" type="submit" style="font-size:0.8rem;padding:0.25rem 0.5rem;color:#ef4444;">Dismiss</button>
                                    </form>
                                @endif
                            </div>
                        </div>
                    </article>
                @endforeach
            </div>
        </section>
    @endif

    <section style="margin-top:1rem;">
        <h2>Brand-relevant topics</h2>
        @forelse ($topics as $topic)
            <article class="card panel trend-card">
                <div class="trend-section-heading">
                    <div>
                        <span class="badge badge--pending">{{ \Illuminate\Support\Str::headline($topic->category) }}</span>
                        @if ($topic->momentum)
                            <span class="badge badge--active">{{ \Illuminate\Support\Str::headline($topic->momentum) }}</span>
                        @else
                            <span class="badge badge--pending">Momentum unavailable</span>
                        @endif
                        <h3 style="margin:.7rem 0 .35rem;">{{ $topic->title }}</h3>
                        <p class="muted">{{ $topic->description ?: $topic->summary }}</p>
                    </div>
                    <div class="trend-score">
                        <strong>{{ $topic->relevance_score }}</strong>
                        <span class="muted">Relevance</span>
                    </div>
                </div>
                <p>{{ $topic->relevance_reason }}</p>
                <div class="muted">Opportunity score {{ $topic->opportunity_score }} · {{ $topic->sources->count() }} sources · Researched {{ $topic->researched_at->diffForHumans() }}</div>
                <div class="trend-source-list">
                    @foreach ($topic->sources->take(3) as $source)
                        <a href="{{ $source->url }}" target="_blank" rel="noopener noreferrer">{{ $source->source_name }}: {{ $source->title }}</a>
                    @endforeach
                </div>
                <div class="trend-actions">
                    <a class="button-secondary" href="{{ route('brands.trends.show', [$brand, $topic]) }}">View evidence</a>
                    @foreach (['relevant' => 'Relevant', 'irrelevant' => 'Not relevant', 'saved' => 'Save'] as $value => $label)
                        <form method="POST" action="{{ route('brands.trends.feedback', [$brand, $topic]) }}">
                            @csrf
                            <input type="hidden" name="feedback" value="{{ $value }}">
                            <button class="button-secondary" type="submit">{{ $label }}</button>
                        </form>
                    @endforeach
                    <form method="POST" action="{{ route('brands.trends.feedback', [$brand, $topic]) }}">
                        @csrf
                        <input type="hidden" name="feedback" value="dismissed">
                        <button class="button-secondary" type="submit">Dismiss</button>
                    </form>
                </div>
            </article>
        @empty
            <div class="card panel">
                @if (!empty($lastResearch) && $lastResearch->result_state === 'no_relevant_topics')
                    <p class="muted">Sources returned data but no trends matched your brand relevance threshold. Try running research with more brand keywords configured.</p>
                @elseif (!empty($lastResearch) && $lastResearch->result_state === 'all_sources_unavailable')
                    <p class="muted">All research sources are currently unavailable. Check source configuration.</p>
                @elseif (!empty($lastResearch) && $lastResearch->result_state === 'configuration_required')
                    <p class="muted">Research sources need configuration before research can run.</p>
                @else
                    <p class="muted">No researched topics match this brand and filter. Start research with a configured source to discover evidence-backed results.</p>
                @endif
            </div>
        @endforelse
        <div style="margin-top:1rem;">{{ $topics->links() }}</div>
    </section>
</x-app-layout>
