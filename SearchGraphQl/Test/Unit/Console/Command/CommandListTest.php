<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Test\Unit\Console\Command;

use Magento\Framework\Lock\LockManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Every bin/magento call builds every command, also where there is no database yet (a build server, before an
 * install). So a command of ours must be cheap to build: each of its arguments a proxy, which builds nothing until
 * the command runs. A proxy of the command itself is no help: listing asks it for its name, which builds it all.
 */
class CommandListTest extends TestCase
{
    /**
     * Magento's own lock manager is lazy already: it picks its backend at the first lock
     */
    private const LAZY = [LockManagerInterface::class];

    public function testNoCommandBuildsAnythingUntilItRuns(): void
    {
        $di = simplexml_load_string((string)file_get_contents(dirname(__DIR__, 4) . '/etc/di.xml'));
        $this->assertNotFalse($di);
        $commands = array_map(
            'strval',
            $di->xpath('type[@name="Magento\Framework\Console\CommandListInterface"]//item') ?: []
        );
        $this->assertNotEmpty($commands);

        $eager = [];
        foreach ($commands as $command) {
            if (!class_exists($command)) {
                $eager[] = $command;
                continue;
            }
            foreach ((new \ReflectionMethod($command, '__construct'))->getParameters() as $parameter) {
                $type = $parameter->getType();
                if (!$type instanceof \ReflectionNamedType || $type->isBuiltin()
                    || in_array($type->getName(), self::LAZY, true)
                ) {
                    continue;
                }
                $configured = $di->xpath(sprintf(
                    'type[@name="%s"]/arguments/argument[@name="%s"]',
                    $command,
                    $parameter->getName()
                )) ?: [];
                if ((string)($configured[0] ?? '') !== $type->getName() . '\Proxy') {
                    $eager[] = $command . '::$' . $parameter->getName();
                }
            }
        }

        $this->assertSame([], $eager);
    }
}
