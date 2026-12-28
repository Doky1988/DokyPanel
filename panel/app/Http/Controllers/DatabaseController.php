<?php

namespace App\Http\Controllers;

use App\Models\Database;
use App\Services\AgentClient;
use App\Services\AgentException;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class DatabaseController extends Controller
{
    private const ID_REGEX = '/^[a-z][a-z0-9_]{1,31}$/';

    private const RESERVED = ['dokypanel', 'mysql', 'information_schema', 'performance_schema', 'sys', 'test'];

    public function index(): View
    {
        return view('databases.index', [
            'databases' => Database::latest()->get(),
        ]);
    }

    public function store(Request $request, AgentClient $agent): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:32'],
            'username' => ['required', 'string', 'max:32'],
            'password' => ['nullable', 'string', 'min:10', 'max:64'],
        ]);

        $name = strtolower(trim($data['name']));
        $user = strtolower(trim($data['username']));
        $password = $data['password'] ?: Str::password(20, symbols: false);

        $errors = [];
        foreach (['name' => $name, 'username' => $user] as $field => $value) {
            if (! preg_match(self::ID_REGEX, $value)) {
                $errors[$field] = 'Csak kisbetű, szám és alulvonás használható, 2-32 karakter, betűvel kezdődik.';
            }
            if (in_array($value, self::RESERVED, true)) {
                $errors[$field] = 'Ez a név fenntartott.';
            }
        }
        if (Database::where('name', $name)->exists()) {
            $errors['name'] = 'Már létezik ilyen nevű adatbázis.';
        }
        if (Database::where('username', $user)->exists()) {
            $errors['username'] = 'Már létezik ilyen nevű adatbázis-felhasználó.';
        }
        if (! preg_match('/^[A-Za-z0-9!@#%^&*()_+\-=\[\]{}:.,?\/~]{10,64}$/', $password)) {
            $errors['password'] = 'A jelszó 10-64 karakter legyen, szóköz, idézőjel, pontosvessző, backtick és backslash nélkül.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        try {
            $agent->dbApply($name, $user, $password);
        } catch (AgentException $e) {
            return back()->withInput($request->except(['password']))->with('error', 'Az adatbázis létrehozása sikertelen: '.$e->getMessage());
        }

        Database::create(['name' => $name, 'username' => $user, 'password' => $password]);
        AuditLogger::log('db.create', $name, 'felhasználó: '.$user);

        return redirect()->route('databases.index')->with('success',
            "Az adatbázis létrejött. Adatbázis: {$name} · Felhasználó: {$user} · Jelszó: {$password} – jegyezd fel most, mert többé nem jelenik meg.");
    }

    public function password(Request $request, Database $database, AgentClient $agent): RedirectResponse
    {
        $data = $request->validate(['password' => ['nullable', 'string', 'min:10', 'max:64']]);
        $password = $data['password'] ?: Str::password(20, symbols: false);
        if (! preg_match('/^[A-Za-z0-9!@#%^&*()_+\-=\[\]{}:.,?\/~]{10,64}$/', $password)) {
            throw ValidationException::withMessages(['password' => 'A jelszó 10-64 karakter legyen, szóköz, idézőjel, pontosvessző, backtick és backslash nélkül.']);
        }

        try {
            $agent->dbPassword($database->username, $password);
        } catch (AgentException $e) {
            return back()->with('error', 'A jelszó módosítása sikertelen: '.$e->getMessage());
        }

        $database->password = $password;
        $database->save();
        AuditLogger::log('db.password', $database->name);

        return redirect()->route('databases.index')->with('success',
            "Az adatbázis-felhasználó új jelszava: {$password} – jegyezd fel most, mert többé nem jelenik meg.");
    }

    public function dump(Database $database, AgentClient $agent): Response|RedirectResponse
    {
        try {
            $stream = $agent->databaseDumpStream($database->name);
        } catch (AgentException $e) {
            return redirect()->route('databases.index')->with('error', 'A mentés sikertelen: '.$e->getMessage());
        }

        AuditLogger::log('db.dump', $database->name);
        $filename = $database->name.'-'.now()->format('Ymd-His').'.sql';

        return response()->streamDownload(function () use ($stream) {
            try {
                while (! $stream->eof()) {
                    echo $stream->read(65536);
                }
            } finally {
                $stream->close();
            }
        }, $filename, [
            'Content-Type' => 'application/sql; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function destroy(Database $database, AgentClient $agent): RedirectResponse
    {
        $name = $database->name;

        try {
            $agent->dbDelete($database->name, $database->username);
        } catch (AgentException $e) {
            return back()->with('error', 'A törlés sikertelen: '.$e->getMessage());
        }

        $database->delete();
        AuditLogger::log('db.delete', $name);

        return redirect()->route('databases.index')->with('success', 'A(z) '.$name.' adatbázis és a hozzá tartozó felhasználó törölve.');
    }
}
