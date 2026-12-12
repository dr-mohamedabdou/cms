<?php

declare(strict_types=1);

namespace Cms\Install\Command;

use Cms\Auth\Password\PasswordPolicy;
use Cms\Contracts\Validation\ValidationException;
use Cms\Http\Response\Responses;
use Cms\Install\InstallationFailedException;
use Cms\Install\Installer;
use Cms\Install\InstallRequest;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Non-interactive installation (INSTALLATION.md §4). Secrets come from
 * environment variables named in the file, never from the file itself.
 */
#[AsCommand(name: 'install', description: 'Install the CMS from a JSON configuration file')]
final class InstallCommand extends Command
{
    public function __construct(private readonly Installer $installer, private readonly PasswordPolicy $passwords)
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
            $request = InstallRequest::fromArray($this->toFields((string) file_get_contents($path)), $this->passwords);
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
        if ($result->starterPack !== '') {
            // stdout stays valid JSON; the next step goes to stderr.
            $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            $errors->writeln(sprintf('The starter pack %s was recorded. Apply it now with: php bin/cms pack:apply --pending', $result->starterPack));
        }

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
        $pack = $data['starter_pack'] ?? null;
        if ($pack !== null && (!is_array($pack) || !is_string($pack['slug'] ?? null) || !is_bool($pack['sample_content'] ?? false))) {
            throw new \InvalidArgumentException('"starter_pack" must be an object: {"slug": "...", "sample_content": false}.');
        }
        $db = is_array($data['database'] ?? null) ? $data['database'] : [];
        $site = is_array($data['site'] ?? null) ? $data['site'] : [];
        if (array_key_exists('password', $db)) {
            throw new \InvalidArgumentException('Put the database password in an environment variable and name it in "database.password_env".');
        }

        $password = is_string($db['password_env'] ?? null) ? self::env($db['password_env']) : '';

        $admin = is_array($data['admin'] ?? null) ? $data['admin'] : [];
        if (array_key_exists('password', $admin)) {
            throw new \InvalidArgumentException('Put the administrator password in an environment variable and name it in "admin.password_env".');
        }
        if (!is_string($admin['password_env'] ?? null)) {
            throw new \InvalidArgumentException('Name the environment variable holding the administrator password in "admin.password_env".');
        }
        $adminPassword = self::env($admin['password_env']);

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
            'admin_email' => $admin['email'] ?? null,
            'admin_name' => $admin['name'] ?? null,
            'admin_password' => $adminPassword,
            'starter_pack' => is_array($pack) ? $pack['slug'] : '',
            'starter_pack_sample' => is_array($pack) && ($pack['sample_content'] ?? false) === true,
        ];
    }

    private static function env(string $name): string
    {
        $value = getenv($name);
        if ($value === false) {
            throw new \InvalidArgumentException(sprintf('The environment variable %s is not set.', $name));
        }

        return $value;
    }
}
