<?php

declare(strict_types=1);

namespace Siberfx\LogBus\Console;

use Illuminate\Console\Command;
use Siberfx\LogBus\LogBusManager;
use Throwable;

class InstallCommand extends Command
{
    protected $signature = 'log-bus:install
        {--store=* : Only prepare the given store(s) instead of the default and fallback store}
        {--set-channel : Set LOG_CHANNEL to the log-bus channel in your .env file}
        {--no-publish : Do not publish the configuration file}';

    protected $description = 'Publish the Log Bus configuration and prepare the log stores (tables, indexes)';

    public function handle(LogBusManager $bus): int
    {
        if (! $this->option('no-publish')) {
            $this->callSilently('vendor:publish', ['--tag' => 'log-bus-config']);
            $this->components->info('Configuration available at [config/log-bus.php].');
        }

        $stores = $this->option('store') ?: $bus->activeStores();
        $failed = false;

        foreach ($stores as $store) {
            try {
                $bus->install($store);
                $this->components->twoColumnDetail("Store [{$store}]", '<fg=green;options=bold>READY</>');
            } catch (Throwable $e) {
                $isFallbackAvailable = $store === $bus->getDefaultStore() && $bus->getFallbackStore() !== null;
                $failed = $failed || ! $isFallbackAvailable;

                $this->components->twoColumnDetail("Store [{$store}]", '<fg=red;options=bold>FAILED</>');
                $this->components->warn($e->getMessage());
            }
        }

        $channel = (string) config('log-bus.channel.name', 'log-bus');

        if ($this->option('set-channel')) {
            $this->setLogChannel($channel);
        } elseif (config('logging.default') !== $channel) {
            $this->components->info("Set LOG_CHANNEL={$channel} in your .env file (or re-run with --set-channel) to start logging to the database.");
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    protected function setLogChannel(string $channel): void
    {
        $path = $this->laravel->environmentFilePath();

        if (! is_file($path) || ! is_writable($path)) {
            $this->components->warn("Could not update [{$path}]. Set LOG_CHANNEL={$channel} yourself.");

            return;
        }

        $contents = (string) file_get_contents($path);

        $contents = preg_match('/^LOG_CHANNEL=.*$/m', $contents) === 1
            ? (string) preg_replace('/^LOG_CHANNEL=.*$/m', "LOG_CHANNEL={$channel}", $contents)
            : rtrim($contents)."\n\nLOG_CHANNEL={$channel}\n";

        file_put_contents($path, $contents);

        $this->components->info("LOG_CHANNEL={$channel} written to your .env file.");
    }
}
