<?php

use App\Providers\AppServiceProvider;
use App\Providers\EmailCheckServiceProvider;
use App\Providers\TwoFactorServiceProvider;

return [
    AppServiceProvider::class,
    EmailCheckServiceProvider::class,
    TwoFactorServiceProvider::class,
];
