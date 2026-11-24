<?php

declare(strict_types=1);

namespace App\Projects\Queue;

/**
 * Marks a queued job that belongs to the platform itself (provisioning,
 * migrations of the projects…), not to a project: it carries no project
 * reference and runs in the context of the installation, also when
 * `projects.queue.require_ref` refuses every other job without a reference.
 */
interface PlatformJob {}
