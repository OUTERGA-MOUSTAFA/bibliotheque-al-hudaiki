<?php

namespace App\Services\Ai;

use RuntimeException;

// Google refuse la requête : limite par minute ou par jour de la clé atteinte (HTTP 429)
class QuotaDepasse extends RuntimeException {}
