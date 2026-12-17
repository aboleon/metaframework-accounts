<?php

declare(strict_types=1);

namespace MetaFramework\Accounts\Accessors;

use MetaFramework\Accounts\Models\Account;
use MetaFramework\Accounts\Validators\AccountMailValidator;

class InvoiceRecipientAccessor
{
    public function __construct(private readonly Account $client) {}

    /** @return array<int, array{id: int, name: string, email: string, main: bool}> */
    public function options(): array
    {
        $validator = new AccountMailValidator;
        $options = [];
        $seen = [];

        foreach ([$this->client, ...$this->client->agents] as $account) {
            $result = $validator->validate($account);
            $key = strtolower($result['email']);
            if (!$result['is_valid'] || isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $options[$account->id] = [
                'id' => $account->id,
                'name' => trim($account->first_name . ' ' . $account->last_name),
                'email' => $result['email'],
                'main' => $account === $this->client,
            ];
        }

        return $options;
    }
}
