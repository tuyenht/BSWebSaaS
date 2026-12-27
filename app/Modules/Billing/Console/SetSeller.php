<?php

declare(strict_types=1);

namespace App\Modules\Billing\Console;

use App\Modules\Billing\Support\Seller;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Sets the company that sells, as payment requests print it (Seller), the way `billing:transfer-account` sets the
 * receiving account: --name, --tax-code and --address are given together and replace the seller set; each is tidied
 * or the whole command is refused, nothing written. Before a change is written the command prints what it will save
 * and asks to go on; --yes answers for a script, and with --no-interaction and no --yes nothing is written. A change
 * is written with its line of the Audit log, named `console`; the same seller again writes nothing and asks nothing.
 * With no option, prints the seller set, or says that none is, or that the one stored cannot be read (setting it
 * again replaces it), and what that leaves out.
 */
final class SetSeller extends Command
{
    #[\Override]
    protected $signature = 'billing:seller
        {--name= : The company\'s name, as registered}
        {--tax-code= : Its tax code: 10 digits, 10 digits and -3 for a branch, or 12 digits}
        {--address= : Its registered address}
        {--yes : Save without asking (scripts); the seller is still printed first}';

    #[\Override]
    protected $description = 'Set the company printed as the seller on payment requests, or show the one set';

    public function handle(): int
    {
        $given = array_filter(
            ['name' => $this->option('name'), 'tax_code' => $this->option('tax-code'), 'address' => $this->option('address')],
            static fn (mixed $value): bool => $value !== null,
        );

        if ($given === []) {
            $current = Seller::current();
            if ($current === null) {
                $this->warn(Seller::isStored()
                    ? 'A seller is stored but cannot be read: customers are offered no payment request to print. Give --name, --tax-code and --address to set it again; that replaces the stored one.'
                    : 'No seller is set: customers are offered no payment request to print.');

                return self::SUCCESS;
            }
            $this->show('Seller set', $current);

            return self::SUCCESS;
        }

        $name = $given['name'] ?? null;
        $taxCode = $given['tax_code'] ?? null;
        $address = $given['address'] ?? null;
        if (! is_string($name) || ! is_string($taxCode) || ! is_string($address)) {
            $this->error('Give --name, --tax-code and --address together. Nothing was changed.');

            return self::FAILURE;
        }

        try {
            $seller = Seller::tidy($name, $taxCode, $address);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage().' Nothing was changed.');

            return self::FAILURE;
        }

        if (Seller::current()?->toArray() === $seller->toArray()) {
            $this->show('Seller unchanged', $seller);

            return self::SUCCESS;
        }

        $this->show('Seller to save', $seller);
        if ($this->option('yes') !== true && ! $this->confirm('Is every value above right? Save this seller', false)) {
            $this->warn('Nothing was changed.');

            return self::FAILURE;
        }

        $this->show($seller->save('console') ? 'Seller saved' : 'Seller unchanged', $seller);

        return self::SUCCESS;
    }

    private function show(string $title, Seller $seller): void
    {
        $this->info($title.':');
        $this->line("  Name: {$seller->name}");
        $this->line("  Tax code: {$seller->taxCode}");
        $this->line("  Address: {$seller->address}");
    }
}
