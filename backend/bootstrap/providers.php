<?php

use App\Providers\AppServiceProvider;
use App\Providers\BellEmailServiceProvider;
use App\Providers\EmailCheckServiceProvider;
use App\Providers\TwoFactorServiceProvider;

return [
    AppServiceProvider::class,
    BellEmailServiceProvider::class,
    EmailCheckServiceProvider::class,
    TwoFactorServiceProvider::class,
];
