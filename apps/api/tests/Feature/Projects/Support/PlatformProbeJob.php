<?php

declare(strict_types=1);

namespace Tests\Feature\Projects\Support;

use App\Projects\Queue\PlatformJob;

class PlatformProbeJob extends ProbeJob implements PlatformJob {}
