<?php

declare(strict_types=1);

namespace App\Modules\Billing\Console;

use App\Modules\Billing\Support\TransferAccount;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Sets the bank account that receives the transfers of gateway `self` (staff, until a «Cài đặt thanh toán»
 * screen is drawn). The three of --bin, --number and --name are given together and replace the account
 * set, the optional --prefix with them (left out: no prefix). Each value is tidied into its one spelling
 * (TransferAccount) or the whole command is refused, nothing written. Before a change is written the
 * command prints the account it will save (BIN, number, name, the content of a sample order) and asks to
 * go on, so a mistyped digit is caught by reading it back; --yes answers for a script, and with
 * --no-interaction and no --yes nothing is written. A change is written with its line of the Audit log,
 * named `console`; the same account again writes nothing and asks nothing. With no option, prints the
 * account set, or says that none is, or that the one stored cannot be read (setting it again replaces it).
 */
final class SetTransferAccount extends Command
{
    #[\Override]
    protected $signature = 'billing:transfer-account
        {--bin= : The receiving bank\'s BIN, 6 digits}
        {--number= : The account number}
        {--name= : The account holder\'s name, as the bank prints it}
        {--prefix= : Optional: 1 to 8 capital letters or digits written before the order code in the transfer content}
        {--yes : Save without asking (scripts); the account is still printed first}';

    #[\Override]
    protected $description = 'Set the bank account that receives payments by transfer (VietQR), or show the one set';

    public function handle(): int
    {
        $given = array_filter(
            ['bin' => $this->option('bin'), 'number' => $this->option('number'), 'name' => $this->option('name'), 'prefix' => $this->option('prefix')],
            static fn (mixed $value): bool => $value !== null,
        );

        if ($given === []) {
            $current = TransferAccount::current();
            if ($current === null) {
                $this->warn(TransferAccount::isStored()
                    ? 'A transfer account is stored but cannot be read: checkouts by transfer are refused. Give --bin, --number and --name to set it again; that replaces the stored one.'
                    : 'No transfer account is set: checkouts by transfer are refused.');

                return self::SUCCESS;
            }
            $this->show('Transfer account set', $current);

            return self::SUCCESS;
        }

        $bin = $given['bin'] ?? null;
        $number = $given['number'] ?? null;
        $name = $given['name'] ?? null;
        $prefix = $given['prefix'] ?? null;
        if (! is_string($bin) || ! is_string($number) || ! is_string($name)) {
            $this->error('Give --bin, --number and --name together. Nothing was changed.');

            return self::FAILURE;
        }

        try {
            $account = TransferAccount::tidy($bin, $number, $name, is_string($prefix) ? $prefix : null);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage().' Nothing was changed.');

            return self::FAILURE;
        }

        if (TransferAccount::current()?->toArray() === $account->toArray()) {
            $this->show('Transfer account unchanged', $account);

            return self::SUCCESS;
        }

        $this->show('Transfer account to save', $account);
        if ($this->option('yes') !== true && ! $this->confirm('Is every value above right? Save this account', false)) {
            $this->warn('Nothing was changed.');

            return self::FAILURE;
        }

        $this->show($account->save('console') ? 'Transfer account saved' : 'Transfer account unchanged', $account);

        return self::SUCCESS;
    }

    private function show(string $title, TransferAccount $account): void
    {
        $this->info($title.':');
        $this->line("  BIN: {$account->bankBin}");
        $this->line("  Number: {$account->accountNumber}");
        $this->line("  Name: {$account->accountName}");
        $this->line('  Content: '.$account->contentFor('ABCD1234').' (for order code ABCD1234)');
    }
}
