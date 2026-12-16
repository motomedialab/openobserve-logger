<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Support;

use WeakMap;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Support\Facades\Context;

/**
 * Tracks the jobs running in this process in hidden Context, innermost last, so a job that runs
 * another job synchronously gets its own origin back once the child returns.
 */
final class JobOriginStack
{
    public const string CONTEXT_KEY = 'openobserve_jobs';

    /**
     * @var WeakMap<Job, true>
     */
    private WeakMap $running;

    public function __construct()
    {
        $this->running = new WeakMap();
    }

    public static function current(): ?string
    {
        $jobs = Context::getHidden(JobOriginStack::CONTEXT_KEY);

        if (! is_array($jobs) || $jobs === []) {
            return null;
        }

        $job = end($jobs);

        return is_string($job) ? $job : null;
    }

    /**
     * A sync job runs on a copy of its parent's Context, so it adds itself to the parent's stack. Any other
     * job starts a fresh stack, as the stack of the job that queued it arrives with its Context payload.
     */
    public function start(Job $job): void
    {
        $this->running[$job] = true;

        if ($job instanceof SyncJob && is_array(Context::getHidden(JobOriginStack::CONTEXT_KEY))) {
            Context::pushHidden(JobOriginStack::CONTEXT_KEY, $job->resolveName());

            return;
        }

        Context::addHidden(JobOriginStack::CONTEXT_KEY, [$job->resolveName()]);
    }

    /**
     * One attempt can raise more than one finishing event, such as JobExceptionOccurred and JobFailed,
     * so only the first removes the job.
     */
    public function finish(Job $job): void
    {
        if (! isset($this->running[$job])) {
            return;
        }

        unset($this->running[$job]);

        $jobs = Context::getHidden(JobOriginStack::CONTEXT_KEY);

        if (! is_array($jobs) || count($jobs) <= 1) {
            Context::forgetHidden(JobOriginStack::CONTEXT_KEY);

            return;
        }

        Context::popHidden(JobOriginStack::CONTEXT_KEY);
    }
}
