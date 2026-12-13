<?php

// Register FreeScout's runtime aliases without booting Laravel or loading its older PHP parser.
$freescout = dirname(__DIR__, 2).'/.freescout';
require_once $freescout.'/app/Misc/Helper.php';
require_once $freescout.'/vendor/laravel/framework/src/Illuminate/Support/Facades/Facade.php';
require_once $freescout.'/vendor/tormjens/eventy/src/Facades/Events.php';

class_alias(App\Misc\Helper::class, 'Helper');
class_alias(TorMorten\Eventy\Facades\Events::class, 'Eventy');
