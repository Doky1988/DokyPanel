<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class CreateAdmin extends Command
{
    protected $signature = 'dokypanel:admin
        {--email= : Admin e-mail cím (bejelentkezési név)}
        {--name=Admin : Megjelenített név}
        {--password= : Jelszó (ha nincs megadva, generálunk egyet)}
        {--password-stdin : Jelszó beolvasása a szabványos bemenetről}
        {--reset : Meglévő admin jelszavának felülírása}';

    protected $description = 'Create or update the DokyPanel administrator account';

    public function handle(): int
    {
        $email = strtolower(trim((string) $this->option('email')));
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('Adj meg egy érvényes e-mail címet a --email opcióval.');

            return self::FAILURE;
        }

        $password = (string) $this->option('password');
        if ($this->option('password-stdin')) {
            $password = trim((string) fgets(STDIN));
            if ($password === '') {
                $this->error('A szabványos bemeneten nem érkezett jelszó.');

                return self::FAILURE;
            }
        }
        $generated = false;
        if ($password === '') {
            $password = Str::password(20, symbols: true);
            $generated = true;
        }

        $user = User::where('email', $email)->first();
        if ($user && ! $this->option('reset')) {
            $this->error('Ilyen e-mail címmel már létezik felhasználó. Használd a --reset opciót.');

            return self::FAILURE;
        }

        if ($user) {
            $user->name = (string) $this->option('name');
            $user->password = $password;
            $user->setRememberToken(Str::random(60));
            $user->save();
            $user->trustedDevices()->delete();
            $this->info('Admin jelszó frissítve.');
        } else {
            User::create([
                'name' => (string) $this->option('name'),
                'email' => $email,
                'password' => $password,
            ]);
            $this->info('Admin fiók létrehozva.');
        }

        if ($generated) {
            $this->line('EMAIL='.$email);
            $this->line('PASSWORD='.$password);
        }

        return self::SUCCESS;
    }
}
