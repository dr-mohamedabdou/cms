<?php

declare(strict_types=1);

namespace Cms\Install\Command;

use Cms\Contracts\Validation\ValidationException;
use Cms\Http\Response\Responses;
use Cms\Install\InstallationFailedException;
use Cms\Install\Installer;
use Cms\Install\InstallRequest;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Non-interactive installation (INSTALLATION.md §4). Secrets come from
 * environment variables named in the file, never from the file itself.
 */
#[AsCommand(name: 'install', description: 'Install the CMS from a JSON configuration file')]
final class InstallCommand extends Command
{
    /** Sections a later phase will support; rejected instead of silently ignored (ADR-022). */
    private const array NOT_YET_SUPPORTED = ['admin' => 'Phase 4', 'starter_pack' => 'Phase 10'];

    public function __construct(private readonly Installer $installer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('config', null, InputOption::VALUE_REQUIRED, 'Path to the installation JSON file');
        $this->addOption('force', null, InputOption::VALUE_NONE, 'Replace an existing config/app.php');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $path = $input->getOption('config');
        if (!is_string($path) || !is_file($path)) {
            $output->writeln('<error>--config must point to a readable JSON file.</error>');

            return Command::INVALID;
        }

        try {
            $request = InstallRequest::fromArray($this->toFields((string) file_get_contents($path)));
            $result = $this->installer->install($request, (bool) $input->getOption('force'));
        } catch (ValidationException $e) {
            foreach ($e->errors as $field => $error) {
                $output->writeln(sprintf('<error>%s: %s</error>', $field, $error));
            }

            return Command::INVALID;
        } catch (InstallationFailedException|\InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }

        $output->writeln(json_encode($result->toArray(), Responses::JSON_FLAGS | JSON_PRETTY_PRINT));

        return Command::SUCCESS;
    }

    /**
     * Maps the documented JSON format onto the installer's field names.
     *
     * @return array<string, mixed>
     */
    private function toFields(string $json): array
    {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            throw new \InvalidArgumentException('The configuration file is not valid JSON.');
        }
        foreach (self::NOT_YET_SUPPORTED as $section => $phase) {
            if (array_key_exists($section, $data)) {
                throw new \InvalidArgumentException(sprintf('"%s" is not supported yet (planned for %s). Remove it from the file.', $section, $phase));
            }
        }
        $db = is_array($data['database'] ?? null) ? $data['database'] : [];
        $site = is_array($data['site'] ?? null) ? $data['site'] : [];
        if (array_key_exists('password', $db)) {
            throw new \InvalidArgumentException('Put the database password in an environment variable and name it in "database.password_env".');
        }

        $password = '';
        if (is_string($db['password_env'] ?? null)) {
            $env = getenv($db['password_env']);
            if ($env === false) {
                throw new \InvalidArgumentException(sprintf('The environment variable %s is not set.', $db['password_env']));
            }
            $password = $env;
        }

        return [
            'db_host' => $db['host'] ?? null,
            'db_port' => isset($db['port']) && is_int($db['port']) ? (string) $db['port'] : ($db['port'] ?? null),
            'db_name' => $db['name'] ?? null,
            'db_user' => $db['user'] ?? null,
            'db_password' => $password,
            'db_prefix' => $db['prefix'] ?? 'cms_',
            'site_name' => $site['name'] ?? null,
            'base_url' => $site['base_url'] ?? null,
            'default_language' => $site['default_language'] ?? null,
            'languages' => $site['languages'] ?? null,
            'timezone' => $site['timezone'] ?? 'UTC',
            'environment' => $site['environment'] ?? 'production',
        ];
    }
}
