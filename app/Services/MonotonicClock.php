<?php

namespace App\Services;

class MonotonicClock
{
    public function nowSeconds(): float
    {
        return hrtime(true) / 1_000_000_000;
    }
}
