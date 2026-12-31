<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\Role as SpatieRole;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use MongoDB\Laravel\Connection as MongoConnection;

class InstallCommand extends Command
{
    protected $signature = 'app:install {--fresh : Wipe all tables before migrating} {--from-env : Provision a MongoDB installation with deployment credentials}';

    protected $description = 'Setup the initial owner account for OpenKOS';

    public function handle(): int
    {
        if ($this->option('from-env')) {
            return $this->installFromEnvironment();
        }

        $this->setupEnvironment();

        $migrateArgs = ['--force' => true, '--quiet' => true];

        $exitCode = $this->option('fresh')
            ? $this->call('migrate:fresh', $migrateArgs)
            : $this->call('migrate', $migrateArgs);

        if ($exitCode !== 0) {
            return $exitCode;
        }

        if (User::exists()) {
            $this->error('Users already exist. Installation has already been completed.');

            return self::FAILURE;
        }

        $siteName = $this->ask('What is the name of this installation?', 'OpenKOS');

        $country = $this->choice(
            'What country is this installation for?',
            ['ID' => 'Indonesia', 'XX' => 'Other'],
            'ID',
        );

        $appUrl = $this->ask('What is the application URL?', 'http://localhost');

        $timezone = $this->ask(
            'What timezone should be used?',
            $country === 'ID' ? 'Asia/Jakarta' : 'UTC',
        );

        $name = $this->ask('What is the owner\'s name?');

        $email = $this->ask('What is the owner\'s email address?');

        do {
            $password = $this->secret('Choose a password for the owner account');
            $confirm = $this->secret('Confirm the password');

            if ($password !== $confirm) {
                $this->error('Passwords do not match. Please try again.');
            }
        } while ($password !== $confirm);

        $this->call('db:seed', [
            '--class' => RoleAndPermissionSeeder::class,
            '--force' => true,
        ]);

        Setting::set('site_name', $siteName);
        Setting::set('country_code', $country);
        Setting::set('locale', 'en');
        $currency = $country === 'ID' ? 'IDR' : 'USD';
        Setting::set('currency', $currency);
        Setting::set('supported_currencies', [$currency]);
        Setting::set('timezone', $timezone);

        $this->info('Locale set to en.');

        $this->updateEnv([
            'APP_NAME' => $siteName,
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
            'APP_URL' => $appUrl,
        ]);

        $this->createOwner($name, $email, $password);

        $this->info('OpenKOS has been installed successfully!');
        $this->warn("Owner account created: {$name} ({$email})");

        return self::SUCCESS;
    }

    private function installFromEnvironment(): int
    {
        $connection = DB::connection();
        if (! $connection instanceof MongoConnection || $this->option('fresh')) {
            $this->error('Environment installation requires MongoDB and keeps existing data.');

            return self::FAILURE;
        }

        $email = filter_var(getenv('OPENKOS_INSTALL_OWNER_EMAIL'), FILTER_VALIDATE_EMAIL);
        $password = getenv('OPENKOS_INSTALL_OWNER_PASSWORD');
        if ($email === false || $password === false || strlen($password) < 16 || strlen($password) > 72) {
            $this->error('Set a valid owner email and an installation password of 16 to 72 bytes.');

            return self::FAILURE;
        }

        return Cache::store('mongodb')->lock('openkos:install', 180)->block(45, function () use ($connection, $email, $password): int {
            $result = $this->call('migrate', [
                '--database' => $connection->getName(),
                '--path' => 'database/migrations/mongodb',
                '--force' => true,
                '--quiet' => true,
            ]);

            if ($result !== self::SUCCESS) {
                return $result;
            }

            $ownerRole = SpatieRole::query()->where('name', Role::Owner->value)->where('guard_name', 'web')->first();
            if ($ownerRole?->users()->exists()) {
                return self::SUCCESS;
            }

            if (User::where('email', $email)->exists()) {
                $this->error('The requested email is already registered.');

                return self::FAILURE;
            }

            if (! Setting::query()->exists()) {
                app(SettingSeeder::class)->run();
            }

            app(RoleAndPermissionSeeder::class)->run();
            $this->createOwner('OpenKOS Owner', $email, $password);

            return self::SUCCESS;
        });
    }

    private function createOwner(string $name, string $email, string $password): void
    {
        DB::transaction(function () use ($name, $email, $password): void {
            $user = User::create([
                'name' => $name,
                'email' => $email,
                'password' => Hash::make($password),
            ]);
            $user->markEmailAsVerified();
            $user->assignRole(SpatieRole::findOrCreate(Role::Owner->value));
        });
    }

    protected function updateEnv(array $values): void
    {
        if (app()->environment('testing')) {
            return;
        }

        $envPath = base_path('.env');

        if (! file_exists($envPath)) {
            return;
        }

        $env = File::get($envPath);

        foreach ($values as $key => $value) {
            $escaped = str_replace('"', '\"', $value);
            $quoted = str_contains($value, ' ') ? "\"{$escaped}\"" : $escaped;
            $pattern = '/^'.preg_quote($key, '/').'=.*/m';
            $replacement = $key.'='.$quoted;

            if (preg_match($pattern, $env)) {
                $env = preg_replace($pattern, addcslashes($replacement, '\\$'), $env);
            } else {
                $env .= PHP_EOL.$replacement;
            }
        }

        File::put($envPath, $env);
    }

    protected function setupEnvironment(): void
    {
        $envPath = base_path('.env');
        $examplePath = base_path('.env.example');

        if (! File::exists($envPath) && File::exists($examplePath)) {
            File::copy($examplePath, $envPath);
            $this->info('Created .env file from .env.example');

            $this->call('key:generate', ['--force' => true]);

            $this->setupDatabase($envPath);

            $this->reloadDatabaseConfig($envPath);
        }
    }

    protected function setupDatabase(string $envPath): void
    {
        $connection = $this->choice(
            'Which database driver?',
            ['pgsql' => 'PostgreSQL', 'mysql' => 'MySQL', 'sqlite' => 'SQLite'],
            'pgsql',
        );

        $env = File::get($envPath);

        if ($connection === 'sqlite') {
            $env = preg_replace('/^DB_CONNECTION=.*/m', 'DB_CONNECTION=sqlite', $env);
            $env = preg_replace('/^DB_HOST=.*/m', '# DB_HOST=127.0.0.1', $env);
            $env = preg_replace('/^DB_PORT=.*/m', '# DB_PORT=5432', $env);
            $env = preg_replace('/^DB_DATABASE=.*/m', 'DB_DATABASE='.base_path('database/database.sqlite'), $env);
            $env = preg_replace('/^DB_USERNAME=.*/m', '# DB_USERNAME=', $env);
            $env = preg_replace('/^DB_PASSWORD=.*/m', '# DB_PASSWORD=', $env);

            File::put($envPath, $env);
            $this->info('Database configured for SQLite.');

            return;
        }

        $host = $this->ask('Database host?', '127.0.0.1');
        $port = $this->ask('Database port?', $connection === 'pgsql' ? '5432' : '3306');
        $database = $this->ask('Database name?', 'openkos');
        $username = $this->ask('Database username?', 'root');
        $password = $this->secret('Database password?') ?? '';

        $env = preg_replace('/^DB_CONNECTION=.*/m', "DB_CONNECTION={$connection}", $env);
        $env = preg_replace('/^DB_HOST=.*/m', "DB_HOST={$host}", $env);
        $env = preg_replace('/^DB_PORT=.*/m', "DB_PORT={$port}", $env);
        $env = preg_replace('/^DB_DATABASE=.*/m', "DB_DATABASE={$database}", $env);
        $env = preg_replace('/^DB_USERNAME=.*/m', "DB_USERNAME={$username}", $env);
        $env = preg_replace('/^DB_PASSWORD=.*/m', "DB_PASSWORD={$password}", $env);

        File::put($envPath, $env);
        $this->info("Database configured for {$connection}.");
    }

    protected function reloadDatabaseConfig(string $envPath): void
    {
        $values = [];

        foreach (file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            if (str_starts_with($line, '#')) {
                continue;
            }

            if (str_contains($line, '=')) {
                [$key, $value] = explode('=', $line, 2);
                $values[trim($key)] = trim($value);
            }
        }

        $connection = $values['DB_CONNECTION'] ?? config('database.default');

        config(['database.default' => $connection]);
        config(["database.connections.{$connection}.host" => $values['DB_HOST'] ?? '']);
        config(["database.connections.{$connection}.port" => $values['DB_PORT'] ?? '']);
        config(["database.connections.{$connection}.database" => $values['DB_DATABASE'] ?? '']);
        config(["database.connections.{$connection}.username" => $values['DB_USERNAME'] ?? '']);
        config(["database.connections.{$connection}.password" => $values['DB_PASSWORD'] ?? '']);

        DB::purge($connection);
    }
}
