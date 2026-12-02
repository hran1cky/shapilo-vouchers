<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\CreateShopAction;
use App\Models\Shop;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class CreateShopCommand extends Command
{
    protected $signature = 'shop:create {name : Názov obchodu} {--slug= : URL slug (predvolene odvodený z názvu)}';

    protected $description = 'Vytvorí obchod a vypíše jeho API kľúč (zobrazí sa iba raz).';

    public function handle(CreateShopAction $action): int
    {
        $name = (string) $this->argument('name');
        $slug = (string) ($this->option('slug') ?: Str::slug($name));

        $validator = Validator::make(compact('name', 'slug'), [
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', 'max:64', 'not_in:api,up', 'unique:shops,slug'],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        /** @var Shop $shop */
        [$shop, $apiKey] = $action->execute($name, $slug);

        $this->info("Obchod „{$shop->name}“ vytvorený (id {$shop->id}).");
        $this->line('  Formulár:  '.url("/{$shop->slug}/poukazka"));
        $this->line("  API kľúč:  {$apiKey}");
        $this->warn('  Kľúč si uložte – v databáze je iba jeho hash a znova ho nezobrazíme.');

        return self::SUCCESS;
    }
}
