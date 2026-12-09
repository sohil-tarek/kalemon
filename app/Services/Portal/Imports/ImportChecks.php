<?php

namespace App\Services\Portal\Imports;

use App\Models\User;

/**
 * Row checks shared by the school imports. Collects `{row, field, message}` errors for one row.
 */
class ImportChecks
{
    /** @var list<array{row: int, field: string, message: string}> */
    public array $errors = [];

    public function __construct(private int $row) {}

    /**
     * @param  array<string, mixed>  $replace
     */
    public function add(string $field, string $key, array $replace = []): void
    {
        $this->errors[] = ['row' => $this->row, 'field' => $field, 'message' => __('school.import.'.$key, $replace)];
    }

    public function name(string $name): void
    {
        if ($name === '' || mb_strlen($name) > 150) {
            $this->add('full_name', 'name_required');
        }
    }

    /**
     * @param  array<string, bool>  $taken  emails already used by accounts
     * @param  array<string, int>  $seen  emails met earlier in the file => row
     */
    public function email(string $email, array $taken, array &$seen): void
    {
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->add('email', 'email_invalid');
        } elseif (isset($taken[$email])) {
            $this->add('email', 'email_taken');
        } elseif (isset($seen[$email])) {
            $this->add('email', 'email_repeated', ['row' => $seen[$email]]);
        }

        if ($email !== '') {
            $seen[$email] ??= $this->row;
        }
    }

    public function password(string $password): void
    {
        if ($password !== '' && mb_strlen($password) < 8) {
            $this->add('password', 'password_short');
        }
    }

    /**
     * @param  list<string>  $emails
     * @return array<string, bool>
     */
    public static function takenEmails(array $emails): array
    {
        $emails = array_values(array_filter(array_map('mb_strtolower', $emails)));

        return User::query()->whereIn('email', $emails)->pluck('email')
            ->mapWithKeys(fn (string $email): array => [mb_strtolower($email) => true])->all();
    }

    /**
     * "a | b ، c" → ['a', 'b', 'c']
     *
     * @return list<string>
     */
    public static function split(string $value): array
    {
        return preg_split('/\s*[|،,;]\s*/u', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
