<?php

use App\Payments\DispatchDuePayments;
use Illuminate\Support\Facades\Schedule;

Schedule::call(new DispatchDuePayments)
    ->name('exporter-payments')
    ->everyTenSeconds();
