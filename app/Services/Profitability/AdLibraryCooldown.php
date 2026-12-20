<?php

namespace App\Services\Profitability;

/** A status code means this request started the cooldown. Zero means no request was sent. */
final class AdLibraryCooldown extends \RuntimeException {}
