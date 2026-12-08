                <form method="POST" action="{{ route('video-projects.script', $project->id) }}"
                      id="scriptRewriteForm" data-modal="confirmScriptRewrite" onsubmit="return vpLockForm(this)">
                    @csrf
                    <input type="hidden" name="operation_id" value="{{ $operationId }}">
                    <input type="hidden" name="mode" value="rewrite_script">
                    <input type="hidden" name="ideas_stage_id" value="{{ $ideasStageId }}">
                </form>
                <button type="button" class="vp-btn sm" data-toggle="modal" data-target="#confirmScriptRewrite"
                        data-busy="Đang viết…">Viết lại từ bộ ý tưởng rev {{ $revision }} (tính phí)</button>
                @include('modal.confirm_action', [
                    'id' => 'confirmScriptRewrite',
                    'form' => 'scriptRewriteForm',
                    'content' => 'Chỉ gọi '.$writerModel.' viết một kịch bản MỚI từ bộ ý tưởng rev '.$revision.' — không gọi lại bước đề xuất ý tưởng. Kịch bản cũ và bản đang dùng giữ nguyên đến khi duyệt bản mới — tác vụ này tính tiền.',
                    'detail' => $writerEstimate === null ? '' : 'Dự toán '.$writerEstimate['model'].' ≈ $'.number_format($writerEstimate['usd'], 3).' (nếu dùng hết trần '.number_format((int) $writerEstimate['max_output_tokens'], 0, ',', '.').' token ra ≈ $'.number_format($writerEstimate['max_usd'], 3).'); token vào ước theo độ dài chữ, không phải mức phí bảo đảm.',
                ])
