<?php
declare(strict_types=1);

// Sanal Ofis durum uç noktası (salt okunur). Ayrıntılar: app/Ofis.php
require __DIR__ . '/app/bootstrap.php';

Vexa\Ofis::serve();
