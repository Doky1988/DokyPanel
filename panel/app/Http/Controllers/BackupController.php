<?php

namespace App\Http\Controllers;

use App\Services\AgentClient;
use App\Services\AgentException;
use App\Services\AuditLogger;
use App\Support\Format;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class BackupController extends Controller
{
    private const PARTS = ['databases' => 'Adatbázisok', 'www' => 'Weboldalak', 'mail' => 'Levelezés', 'etc' => 'Konfigurációk'];

    public function index(AgentClient $agent): View
    {
        $backups = [];
        $keep = 7;
        $error = null;
        try {
            $res = $agent->backupList();
            $backups = $res['backups'] ?? [];
            $keep = (int) ($res['keep'] ?? 7);
        } catch (AgentException $e) {
            $error = $e->getMessage();
        }

        $total = array_sum(array_map(fn ($b) => (int) ($b['size_bytes'] ?? 0), $backups));

        return view('backup.index', [
            'backups' => $backups,
            'keep' => $keep,
            'totalSize' => $total,
            'agentError' => $error,
            'parts' => self::PARTS,
        ]);
    }

    public function run(AgentClient $agent): RedirectResponse
    {
        try {
            $res = $agent->backupRun();
        } catch (AgentException $e) {
            AuditLogger::log('backup.run', null, 'Hiba: '.$e->getMessage());

            return back()->with('error', 'A mentés sikertelen: '.$e->getMessage());
        }

        $b = $res['backup'] ?? [];
        $id = (string) ($b['id'] ?? '?');
        AuditLogger::log('backup.run', $id, 'Méret: '.Format::bytes((int) ($b['size_bytes'] ?? 0)));

        return redirect()->route('backup.index')->with('success',
            'A biztonsági mentés elkészült: '.$id.' ('.Format::bytes((int) ($b['size_bytes'] ?? 0)).', részek: '.implode(', ', $b['parts'] ?? []).').');
    }

    public function restore(Request $request, string $id, AgentClient $agent): RedirectResponse
    {
        if (! preg_match('/^\d{8}-\d{6}$/', $id)) {
            abort(404);
        }
        $request->validate([
            'parts' => ['required', 'array', 'min:1'],
            'parts.*' => ['string'],
        ], [
            'parts.required' => 'Jelölj ki legalább egy visszaállítandó részt.',
            'parts.array' => 'Érvénytelen visszaállítási kérés.',
            'parts.min' => 'Jelölj ki legalább egy visszaállítandó részt.',
        ]);

        $parts = array_values(array_intersect(array_keys(self::PARTS), (array) $request->input('parts', [])));
        if (! $parts) {
            return back()->with('error', 'Válassz legalább egy visszaállítandó részt.');
        }

        try {
            $res = $agent->backupRestore($id, $parts);
        } catch (AgentException $e) {
            AuditLogger::log('backup.restore', $id, 'Hiba: '.$e->getMessage());

            return back()->with('error', 'A visszaállítás sikertelen: '.$e->getMessage());
        }

        $notes = implode(' ', $res['notes'] ?? []);
        if (empty($res['ok'])) {
            AuditLogger::log('backup.restore', $id, 'Részleges hiba: '.($res['error'] ?? ''));

            return back()->with('error', 'A visszaállítás nem fejeződött be: '.($res['error'] ?? 'ismeretlen hiba').' '.$notes);
        }

        AuditLogger::log('backup.restore', $id, 'Részek: '.implode(', ', $parts));
        $labels = array_map(fn ($p) => self::PARTS[$p] ?? $p, $parts);

        return redirect()->route('backup.index')->with('success',
            'A visszaállítás elkészült ('.implode(', ', $labels).'). '.$notes);
    }

    public function destroy(string $id, AgentClient $agent): RedirectResponse
    {
        if (! preg_match('/^\d{8}-\d{6}$/', $id)) {
            abort(404);
        }
        try {
            $agent->backupDelete($id);
        } catch (AgentException $e) {
            return back()->with('error', 'A törlés sikertelen: '.$e->getMessage());
        }

        AuditLogger::log('backup.delete', $id);

        return redirect()->route('backup.index')->with('success', 'A(z) '.$id.' biztonsági mentés törölve.');
    }
}
