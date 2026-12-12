@extends('layouts.app')

@section('title', 'Điểm theo giày · OOTD Prompt')

@section('content')
    <section class="filters">
        <h1 style="margin:0 0 6px">Điểm outfit theo loại giày</h1>
        <p class="muted" style="margin:0">
            Outfit xếp đúng thứ tự worker phối đồ sẽ chọn khi vẽ đôi giày này: <b>gu</b> xếp hạng theo điểm món, <b>dịp</b> chỉ chặn
            (outfit có món nên tránh ở dịp đó xuống cuối). Điểm = tổng luật phối đồ khớp hashtag outfit: rất hợp +2, hợp +1, nên tránh −3;
            luật tránh đã duyệt = cấm (outfit bị loại). Chỉ outfit có ảnh gốc, không vi phạm <a href="{{ route('styling-rules.index') }}">luật cấm phối</a>.
        </p>

        @if (! $shoe)
            <div class="empty">Chưa có danh sách loại giày (không đọc được từ A51). Chạy <code>php artisan outfit-scores:sync-shoes</code>.</div>
        @else
            <form method="get" action="{{ route('shoe-scores.index') }}" class="sscore__form">
                <label>Loại giày
                    <select name="shoe" onchange="this.form.submit()">
                        @foreach ($types->groupBy('nhom') as $nhom => $group)
                            <optgroup label="{{ $nhom }}">
                                @foreach ($group as $t)
                                    <option value="{{ $t->tag }}" @selected($shoe['shoe']['tag'] === $t->tag)>{{ $t->ten }} ({{ $t->tag }})</option>
                                @endforeach
                            </optgroup>
                        @endforeach
                    </select>
                </label>
                <label>Gu
                    <select name="gu" onchange="this.form.submit()">
                        <option value="">— Không —</option>
                        @foreach ($gus as $g)
                            <option value="{{ $g }}" @selected($gu === $g)>{{ $g }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Dịp
                    <select name="dip" onchange="this.form.submit()">
                        <option value="">— Không —</option>
                        @foreach ($dips as $d)
                            <option value="{{ $d }}" @selected($dip === $d)>{{ $d }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Outfit phải có hashtag
                    <input name="tag" value="{{ $tag }}" placeholder="vd. chanvaymini">
                </label>
                @if ($shoe['shoe']['nhom'] !== \App\Support\OutfitScorer::HEEL_GROUP)
                    <label class="sscore__check"><input type="checkbox" name="got" value="1" @checked($shoe['heel']) onchange="this.form.submit()"> Đôi có gót vừa / cao (áp luật tránh của cao gót)</label>
                @endif
                <label class="sscore__check"><input type="checkbox" name="cam" value="1" @checked(request()->boolean('cam')) onchange="this.form.submit()"> Hiện cả outfit bị loại (có món bị cấm với giày này)</label>
                <button class="btn btn--primary">Xem</button>
            </form>

            <div class="sscore__stats">
                <span class="chip"><b>{{ $stats['tong'] }}</b>&nbsp;outfit</span>
                <span class="chip sscore--good">{{ $stats['phoi_duoc'] }} phối được (≥ +2)</span>
                <span class="chip">{{ $stats['thuong'] }} trung tính (0 – +1)</span>
                <span class="chip sscore--bad">{{ $stats['am'] }} điểm âm</span>
                @if (request()->boolean('cam'))
                    <span class="chip sscore--bad">{{ $stats['cam'] }} bị cấm</span>
                @endif
                <span class="muted" style="font-size:13px">
                    Điểm xếp hạng: {{ $gu ? 'gu '.$gu : ($dip ? 'dịp '.$dip : 'chung (không gu / dịp)') }}@if ($gu && $dip), dịp {{ $dip }} chỉ chặn @endif
                    · khoá <code>{{ $shoe['key'] }}</code>@if ($built) · chấm lúc {{ \Illuminate\Support\Carbon::parse($built)->format('H:i d/m') }} @endif
                </span>
            </div>
        @endif
    </section>

    @if ($shoe)
        @if ($items->isEmpty())
            <div class="empty" style="margin-top:16px">Không có outfit nào.</div>
        @else
            <div class="grid" style="margin-top:16px">
                @foreach ($items as $it)
                    @php($outfit = $it['outfit'])
                    <article class="card {{ $it['forbidden'] ? 'sscore__card--cam' : '' }}">
                        <a href="{{ route('outfits.show', $outfit) }}" class="card__cover" tabindex="-1">
                            <img src="{{ $outfit->coverUrl() }}" alt="{{ $outfit->title }}" loading="lazy">
                        </a>
                        <div class="sscore__head">
                            <span class="muted">#{{ $it['pos'] }}</span>
                            <span class="sscore__score {{ $it['forbidden'] ? 'sscore--bad' : ($it['score_gu'] >= 2 ? 'sscore--good' : ($it['score_gu'] < 0 ? 'sscore--bad' : '')) }}"
                                  title="Điểm {{ $gu ? 'gu '.$gu : ($dip ? 'dịp '.$dip : 'chung') }}">
                                {{ $it['forbidden'] ? 'Cấm' : ($it['score_gu'] ? sprintf('%+d', $it['score_gu']) : '0') }}
                            </span>
                            @if ($it['score_dip'] !== null)
                                <span class="sscore__dip {{ $it['score_dip'] < 0 ? 'sscore--bad' : '' }}" title="Điểm dịp {{ $dip }} (chỉ chặn)">{{ $dip }} {{ $it['score_dip'] ? sprintf('%+d', $it['score_dip']) : '0' }}</span>
                            @endif
                        </div>
                        <a href="{{ route('outfits.show', $outfit) }}" class="card__title">{{ $outfit->title }}</a>
                        <p class="muted">ID {{ $outfit->id }}</p>
                        @php($hits = \App\Http\Controllers\ShoeScoreController::hits($it['hits_gu']))
                        @if ($hits)
                            <div class="sscore__hits">
                                @foreach ($hits as [$name, $w])
                                    <span class="sscore__hit {{ $w > 0 ? 'sscore--good' : 'sscore--bad' }}">{{ $name }} {{ $w <= \App\Support\OutfitScorer::FORBIDDEN_AT ? 'cấm' : sprintf('%+d', $w) }}</span>
                                @endforeach
                            </div>
                        @else
                            <p class="muted">Không món nào có luật</p>
                        @endif
                        @if ($it['score_dip'] !== null && $it['hits_dip'] !== $it['hits_gu'])
                            <div class="sscore__hits" title="Món tính theo dịp {{ $dip }}">
                                <span class="muted" style="font-size:12px">Dịp {{ $dip }}:</span>
                                @foreach (\App\Http\Controllers\ShoeScoreController::hits($it['hits_dip']) as [$name, $w])
                                    <span class="sscore__hit {{ $w > 0 ? 'sscore--good' : 'sscore--bad' }}">{{ $name }} {{ $w <= \App\Support\OutfitScorer::FORBIDDEN_AT ? 'cấm' : sprintf('%+d', $w) }}</span>
                                @endforeach
                            </div>
                        @endif
                        <div class="tags">
                            @foreach ($outfit->hashtags as $h)
                                <a href="{{ route('outfits.index', ['tags' => $h->name]) }}" class="tag">#{{ $h->name }}</a>
                            @endforeach
                        </div>
                    </article>
                @endforeach
            </div>
            {{ $items->links('partials.pagination') }}
        @endif
    @endif
@endsection
