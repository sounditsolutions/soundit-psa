<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Runs scripts/tests/deploy-queue-restart.test.sh inside the suite so CI executes it.
 *
 * That script runs scripts/deploy.sh against a scratch checkout with stand-ins for
 * ssh, php, composer, chown, systemctl, sleep and the clock. It reaches no server.
 */
class DeployQueueRestartScriptTest extends TestCase
{
    public function test_deploy_queue_restart_shell_suite_passes(): void
    {
        $script = dirname(__DIR__, 2).'/scripts/tests/deploy-queue-restart.test.sh';
        $run = new Process(['bash', $script]);
        $run->setTimeout(120);
        $run->run();

        $out = $run->getOutput().$run->getErrorOutput();
        $this->assertSame(0, $run->getExitCode(), "deploy-queue-restart.test.sh failed:\n".$out);
        $this->assertMatchesRegularExpression('/deploy queue restart tests: [1-9][0-9]* passed, 0 failed/', $out);
    }
}
