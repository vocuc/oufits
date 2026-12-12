<?php

use App\Models\User;
use App\Support\OutfitScorer;
use App\Support\ShoeTypes;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Điểm outfit theo loại giày (a90-fe note/diem-outfit-theo-giay.txt)
Artisan::command('outfit-scores:sync-shoes', function () {
    $this->info('Đã đồng bộ '.ShoeTypes::sync().' loại giày từ A51.');
})->purpose('Đồng bộ danh sách loại giày từ A51 (GET /shoe-types)');

Artisan::command('outfit-scores:rebuild {--user= : id tài khoản, bỏ trống = mọi tài khoản đã có điểm} {--shoe= : khoá giày, vd giaymule hoặc giaymule@got}', function () {
    $keys = DB::table('outfit_score_versions')
        ->when($this->option('user'), fn ($q, $u) => $q->where('user_id', (int) $u))
        ->when($this->option('shoe'), fn ($q, $s) => $q->where('shoe_key', $s))
        ->get(['user_id', 'shoe_key']);
    if ($this->option('user') && $this->option('shoe') && $keys->isEmpty()) {
        $keys = collect([(object) ['user_id' => (int) $this->option('user'), 'shoe_key' => $this->option('shoe')]]);
    }
    foreach ($keys as $k) {
        [$tag, $heel] = array_pad(explode('@', $k->shoe_key, 2), 2, null);
        $started = microtime(true);
        $rows = (new OutfitScorer(User::findOrFail($k->user_id)))->rebuild(OutfitScorer::shoe($tag, $heel === 'got'));
        $this->line(sprintf('user %d %s: %d dòng, %.1fs', $k->user_id, $k->shoe_key, $rows, microtime(true) - $started));
    }
})->purpose('Tính lại điểm outfit theo loại giày');
