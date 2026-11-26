<?php

declare(strict_types=1);

namespace Kraz\JsonRpcServerBundle\Command;

use Kraz\JsonRpcServer\Method\ParameterDescriptor;
use Kraz\JsonRpcServerBundle\ServerRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function array_map;
use function implode;
use function sprintf;

#[AsCommand('debug:json-rpc', 'Lists the JSON-RPC servers of the application and the methods they expose')]
final class DebugCommand extends Command
{
    public function __construct(private readonly ServerRegistry $servers)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('server', InputArgument::OPTIONAL, 'The name of a server; all of them by default');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $names = $this->servers->getNames();
        $only  = $input->getArgument('server');
        if ($only !== null) {
            if (! $this->servers->has($only)) {
                $io->error(sprintf('There is no JSON-RPC server named "%s". The configured servers are: "%s".', $only, implode('", "', $names)));

                return Command::FAILURE;
            }

            $names = [$only];
        }

        foreach ($names as $name) {
            $server   = $this->servers->get($name);
            $endpoint = $this->servers->getEndpoint($name);

            $io->section(sprintf('Server "%s"', $name));
            $io->definitionList(
                ['Path' => $endpoint['path'] ?? '(no route of the bundle)'],
                ['Service mapping description' => $endpoint['smd'] ? 'GET ' . ($endpoint['path'] ?? '<path>') . '?smd' : 'off'],
                ['Debug' => $server->getOptions()->debug ? 'yes' : 'no'],
                ['Max batch size' => $server->getOptions()->maxBatchSize === 0 ? 'unlimited' : (string) $server->getOptions()->maxBatchSize],
            );

            $rows = [];
            foreach ($server->getMethods()->all() as $method) {
                $policy     = $server->getAccessPolicy($method);
                $parameters = array_map(
                    static fn (ParameterDescriptor $parameter): string => sprintf('%s%s $%s%s', $parameter->type, $parameter->variadic ? ' ...' : '', $parameter->name, $parameter->optional && ! $parameter->variadic ? ' = ?' : ''),
                    $method->getCallerParameters(),
                );

                $rows[] = [
                    $method->name,
                    implode(', ', $parameters),
                    (string) $method->returnType,
                    match (true) {
                        $policy->public => 'public',
                        $policy->permissions !== [] => implode(' + ', $policy->permissions),
                        default => 'authenticated',
                    },
                    $method->className . '::' . $method->methodName . '()',
                ];
            }

            if ($rows === []) {
                $io->warning('The server exposes no methods. Is a class with #[JsonRpcService] registered as a service?');
                continue;
            }

            $io->table(['Method', 'Parameters', 'Returns', 'Access', 'Handler'], $rows);
        }

        return Command::SUCCESS;
    }
}
