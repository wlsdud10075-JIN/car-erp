<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 📅 그날의 숫자 한 줄(날짜 · 지표 · 값) — `App\Services\Stats\DailyStats` 가 적고 읽는다. */
class DailyStatSnapshot extends Model
{
    protected $guarded = [];

    /** snapshot_date 는 'Y-m-d' 글자 그대로 둔다 — date 캐스트는 SQLite 에 'Y-m-d 00:00:00' 으로 적어 같은 날 다시 적을 때 못 찾는다. */
    protected $casts = ['value' => 'integer'];
}
