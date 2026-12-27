<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schedule;

// Expired mobile tokens are already refused; this removes their rows.
Schedule::command('sanctum:prune-expired --hours=24')->daily();
