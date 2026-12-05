<?php

use App\Models\User;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Validator;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('store:create-admin {email} {name}', function (string $email, string $name): int {
    $validator = Validator::make(compact('email', 'name'), ['email' => ['required', 'email', 'max:254', 'unique:users,email'], 'name' => ['required', 'string', 'max:120']]);
    if ($validator->fails()) {
        $this->error($validator->errors()->first());

        return 1;
    }

    $password = $this->secret('Choose an administrator password (at least 12 characters)');
    $confirmation = $this->secret('Confirm administrator password');
    if (! is_string($password) || strlen($password) < 12 || ! hash_equals($password, (string) $confirmation)) {
        $this->error('Password confirmation failed or the password is too short.');

        return 1;
    }

    User::create(['name' => $name, 'email' => strtolower($email), 'password' => $password]);
    $this->info('Administrator created.');

    return 0;
})->purpose('Create the first administrator without a public registration endpoint');
