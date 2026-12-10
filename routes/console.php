<?php

use Illuminate\Support\Facades\Schedule;

// Nécessite la tâche cron cPanel : * * * * * ~/apps/hub/php ~/apps/hub/current/artisan schedule:run
Schedule::command('hub:audit:prune')->dailyAt('03:30');
