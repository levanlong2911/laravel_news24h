                    <details>
                        <summary class="va-lbl">{{ $label }} — xem chi tiết</summary>
                        @foreach($ideas as $idea)
                            <div class="va-brief" style="border-top:1px solid var(--vp-line)">
                                <div class="line"><span class="k">{{ $idea['id'] ?? '—' }}@if(($idea['id'] ?? null) === $selectedIdeaId) <span class="va-tag ok">Đã chọn</span>@endif</span><span class="v"><b>{{ $idea['title'] ?? '' }}</b></span></div>
                                <div class="line"><span class="k">Ý chính</span><span class="v">{{ $idea['core_idea'] ?? '' }}</span></div>
                                <div class="line"><span class="k">Bộ phận · tính năng</span><span class="v">{{ implode(', ', (array) ($idea['part_refs'] ?? [])) ?: '—' }} · {{ implode(', ', (array) ($idea['feature_refs'] ?? [])) ?: '—' }}</span></div>
                                <div class="line"><span class="k">Mở đầu</span><span class="v">{{ $idea['opening'] ?? '' }}</span></div>
                                <div class="line"><span class="k">Thiết kế + lắp ráp</span><span class="v">{{ $idea['design_assembly'] ?? '' }}</span></div>
                                <div class="line"><span class="k">Ra mắt</span><span class="v">{{ $idea['reveal'] ?? '' }}</span></div>
                                <div class="line"><span class="k">Chạy</span><span class="v">{{ $idea['ride'] ?? '' }}</span></div>
                                <div class="line"><span class="k">Kết</span><span class="v">{{ $idea['ending'] ?? '' }}</span></div>
                                @if(is_array($idea['world'] ?? null))
                                    @include('video-projects.partials.story-world', ['world' => $idea['world']])
                                @endif
                                <div class="line"><span class="k">Âm thanh</span><span class="v">{{ $idea['sound_direction'] ?? '' }}</span></div>
                                <div class="line"><span class="k">Khác lịch sử</span><span class="v">{{ $idea['difference_from_history'] ?? '' }}</span></div>
                                <div class="line"><span class="k">Rủi ro</span><span class="v">{{ implode(' · ', (array) ($idea['risks'] ?? [])) ?: '—' }}</span></div>
                            </div>
                        @endforeach
                    </details>
