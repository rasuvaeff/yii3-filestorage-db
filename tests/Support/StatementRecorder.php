<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageDb\Tests\Support;

use Closure;
use Yiisoft\Db\Command\CommandInterface;

/**
 * Keeps every command a connection hands out, so a test can read the SQL each
 * one ended up with — a builder-style command has none until it is built.
 *
 * @internal
 */
final class StatementRecorder
{
    /** @var list<CommandInterface> */
    private array $commands = [];

    public function __construct(InterceptingConnection $connection)
    {
        $connection->onCreateCommand = function (?string $sql, Closure $proceed): CommandInterface {
            /** @var CommandInterface $command */
            $command = $proceed();
            $this->commands[] = $command;

            return $command;
        };
    }

    /**
     * @return list<string> The statements with their parameters inlined, in the order they were created.
     */
    public function statements(): array
    {
        return array_map(static fn(CommandInterface $command): string => $command->getRawSql(), $this->commands);
    }
}
