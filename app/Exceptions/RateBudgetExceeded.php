<?php

namespace App\Exceptions;

use RuntimeException;

/** Panggilan GitHub ditahan agar kuota tidak habis; aman dicoba lagi setelah reset. */
class RateBudgetExceeded extends RuntimeException {}
