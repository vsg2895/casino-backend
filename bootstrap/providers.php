<?php

use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    // Bonus Template Builder — command registration (app/BonusTemplates).
    App\BonusTemplates\BonusTemplateServiceProvider::class,
    // Big Bright Day events company — routes, middleware, services
    // (app/BigBrightDay). Its migrations are in the DEFAULT folder on purpose.
    App\BigBrightDay\BigBrightDayServiceProvider::class,
];
