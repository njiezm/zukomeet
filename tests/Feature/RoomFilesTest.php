<?php

namespace Tests\Feature;

use App\Models\RoomFile;
use App\Services\RoomFiles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RoomFilesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('meet-files');
    }

    private function upload($room, array $headers, UploadedFile $file)
    {
        return $this->withHeaders($headers + ['Accept' => 'application/json'])->post("/api/salle/{$room->code}/fichiers", ['file' => $file]);
    }

    public function test_admitted_participants_share_and_download_files(): void
    {
        $room = $this->room();
        [, $ha] = $this->enter($room, 'Awa', true);
        [, $hb] = $this->enter($room, 'Paul');

        $id = $this->upload($room, $hb, UploadedFile::fake()->createWithContent('Devis cuisine.pdf', "%PDF-1.4\n%%EOF"))
            ->assertCreated()->assertJsonPath('file.name', 'Devis cuisine.pdf')->assertJsonPath('file.by', 'Paul')
            ->assertJsonPath('file.mine', true)->json('file.id');

        $row = RoomFile::query()->sole();
        Storage::disk('meet-files')->assertExists($row->path);
        $this->assertSame($room->id.'/'.$id, $row->path);
        // Rangé hors du web, sous un nom aléatoire sans extension.
        $this->assertStringNotContainsString('.', basename($row->path));
        $this->assertSame(storage_path('app/private/meet-files'), config('filesystems.disks.meet-files.root'));
        $this->assertFalse(config('filesystems.disks.meet-files.serve'));

        // Annoncé aux autres par la signalisation, sans chemin sur le disque.
        $signal = collect($this->sync($room, $ha, ['after' => 0])->json('signals'))->firstWhere('type', 'file');
        $payload = json_decode($signal['payload'], true);
        $this->assertSame(['action' => 'added', 'id' => $id, 'name' => 'Devis cuisine.pdf', 'size' => 14, 'by' => 'Paul'], array_diff_key($payload, ['at' => 1, 'mine' => 1]));
        $this->assertStringNotContainsString($row->path, $signal['payload']);

        $this->withHeaders($ha)->getJson("/api/salle/{$room->code}/fichiers")->assertOk()
            ->assertJsonPath('files.0.id', $id)->assertJsonPath('files.0.mine', false);

        $response = $this->withHeaders($ha)->get("/api/salle/{$room->code}/fichiers/{$id}")->assertOk();
        $this->assertStringStartsWith('attachment;', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('Devis cuisine.pdf', $response->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame('application/octet-stream', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('sandbox', $response->headers->get('Content-Security-Policy'));
        $this->assertSame("%PDF-1.4\n%%EOF", $response->streamedContent());
    }

    public function test_waiting_room_strangers_and_other_rooms_get_nothing(): void
    {
        $room = $this->room(['lobby' => true]);
        [, $hh] = $this->enter($room, 'Awa', true);
        [, $waiting] = $this->enter($room, 'Paul');
        $id = $this->upload($room, $hh, UploadedFile::fake()->createWithContent('plan.png', "\x89PNG\r\n\x1a\n"))->assertCreated()->json('file.id');

        $this->upload($room, $waiting, UploadedFile::fake()->createWithContent('a.pdf', '%PDF'))->assertForbidden();
        $this->withHeaders($waiting)->getJson("/api/salle/{$room->code}/fichiers")->assertForbidden();
        $this->withHeaders($waiting)->get("/api/salle/{$room->code}/fichiers/{$id}")->assertForbidden();
        $this->flushHeaders()->get("/api/salle/{$room->code}/fichiers/{$id}")->assertUnauthorized();

        $other = $this->room(['lobby' => false]);
        [, $ho] = $this->enter($other, 'Léa');
        $this->withHeaders($ho)->get("/api/salle/{$other->code}/fichiers/{$id}")->assertNotFound();
        $this->withHeaders($ho)->get("/api/salle/{$room->code}/fichiers/{$id}")->assertUnauthorized();
    }

    public function test_programs_and_scripts_are_refused_by_name_and_by_content(): void
    {
        $room = $this->room();
        [, $h] = $this->enter($room, 'Awa', true);

        foreach (['setup.exe', 'facture.pdf.exe', 'script.PS1', 'page.html', 'logo.svg', 'macro.xlsm', 'outil.jar', 'shell.php.jpg', 'install.sh'] as $name) {
            $this->upload($room, $h, UploadedFile::fake()->createWithContent($name, 'contenu'))
                ->assertStatus(422)->assertJsonValidationErrors('file');
        }
        // Le nom dit « pdf » ou « txt », le contenu est un programme ou un script.
        foreach (['MZ'.str_repeat("\0", 60), "\x7FELF\x02\x01", "#!/bin/sh\nrm -rf /", "<?php system(\$_GET['c']);", '<html><script>alert(1)</script>'] as $content) {
            $this->upload($room, $h, UploadedFile::fake()->createWithContent('rapport.pdf', $content))->assertStatus(422);
        }
        // Type réel détecté sur le contenu (pas seulement sur le nom).
        $tmp = tempnam(sys_get_temp_dir(), 'zm');
        file_put_contents($tmp, "\n\n<?php\necho 1;");
        $this->upload($room, $h, new UploadedFile($tmp, 'notes.txt', null, null, true))->assertStatus(422);

        $this->assertSame(0, RoomFile::query()->count());
        $this->assertSame([], Storage::disk('meet-files')->allFiles());
    }

    public function test_size_and_volume_limits(): void
    {
        config(['zukomeet.files.max_mb' => 2, 'zukomeet.files.room_max_mb' => 3, 'zukomeet.files.total_max_mb' => 5]);
        $room = $this->room();
        [, $h] = $this->enter($room, 'Awa', true);

        $this->upload($room, $h, UploadedFile::fake()->create('gros.pdf', 2 * 1024 + 1))->assertStatus(422)
            ->assertJsonPath('errors.file.0', 'Fichier trop lourd : 2 Mo au plus.');
        $this->upload($room, $h, UploadedFile::fake()->create('vide.pdf', 0))->assertStatus(422);
        $this->upload($room, $h, UploadedFile::fake()->create('a.pdf', 2 * 1024))->assertCreated();
        $this->upload($room, $h, UploadedFile::fake()->create('b.pdf', 1024 + 1))->assertStatus(422)
            ->assertJsonPath('errors.file.0', fn ($m) => str_contains($m, 'limite de 3 Mo'));

        // Volume total (toutes salles) : 5 Mo ici.
        $other = $this->room();
        [, $ho] = $this->enter($other, 'Léa', true);
        $this->upload($other, $ho, UploadedFile::fake()->create('c.pdf', 2 * 1024))->assertCreated();
        $third = $this->room();
        [, $ht] = $this->enter($third, 'Marc', true);
        $this->upload($third, $ht, UploadedFile::fake()->create('d.pdf', 1024 + 1))->assertStatus(422)
            ->assertJsonPath('errors.file.0', fn ($m) => str_contains($m, 'espace réservé aux fichiers est plein'));
    }

    public function test_file_names_are_cleaned(): void
    {
        $this->assertSame('passwd', RoomFiles::cleanName('../../etc/passwd'));
        $this->assertSame('devis.pdf', RoomFiles::cleanName('C:\\Users\\Paul\\devis.pdf'));
        $this->assertSame('facturefdp.exe', RoomFiles::cleanName("facture\u{202E}fdp.exe"));
        $this->assertSame('a_b_.pdf', RoomFiles::cleanName('a<b>.pdf'));
        $this->assertSame('fichier.pdf', RoomFiles::cleanName('.pdf'));
        $this->assertSame('fichier', RoomFiles::cleanName("  \0 "));
        $this->assertSame(124, mb_strlen(RoomFiles::cleanName(str_repeat('é', 300).'.pdf')));

        $room = $this->room();
        [, $h] = $this->enter($room, 'Awa', true);
        $this->upload($room, $h, UploadedFile::fake()->createWithContent("<img src=x onerror=alert(1)>.pdf", '%PDF'))
            ->assertCreated()->assertJsonPath('file.name', '_img src=x onerror=alert(1)_.pdf');
    }

    public function test_only_the_author_or_an_organizer_removes_a_file(): void
    {
        $room = $this->room();
        [, $hh] = $this->enter($room, 'Awa', true);
        [, $hb] = $this->enter($room, 'Paul');
        [, $hc] = $this->enter($room, 'Léa');
        $id = $this->upload($room, $hb, UploadedFile::fake()->createWithContent('a.pdf', '%PDF'))->json('file.id');
        $id2 = $this->upload($room, $hb, UploadedFile::fake()->createWithContent('b.pdf', '%PDF'))->json('file.id');

        $this->withHeaders($hc)->deleteJson("/api/salle/{$room->code}/fichiers/{$id}")->assertForbidden();
        $this->withHeaders($hb)->deleteJson("/api/salle/{$room->code}/fichiers/{$id}")->assertOk();
        $this->withHeaders($hh)->deleteJson("/api/salle/{$room->code}/fichiers/{$id2}")->assertOk();
        $this->assertSame(0, RoomFile::query()->count());
        $this->assertSame([], Storage::disk('meet-files')->allFiles());
        $this->assertSame('removed', json_decode(collect($this->sync($room, $hc, ['after' => 0])->json('signals'))->where('type', 'file')->last()['payload'], true)['action']);
    }

    public function test_files_are_deleted_at_the_end_of_the_meeting(): void
    {
        $room = $this->room();
        [, $hh] = $this->enter($room, 'Awa', true);
        $room->forceFill(['session_started_at' => now()])->save();
        $this->upload($room, $hh, UploadedFile::fake()->createWithContent('a.pdf', '%PDF'))->assertCreated();

        $this->withHeaders($hh)->postJson("/api/salle/{$room->code}/quitter", ['hangup' => true]);
        $this->assertSame(0, RoomFile::query()->count());
        $this->assertSame([], Storage::disk('meet-files')->allFiles());
    }

    public function test_scheduled_purge_removes_files_after_24_hours_and_orphans(): void
    {
        $room = $this->room();
        [, $hh] = $this->enter($room, 'Awa', true);
        $this->upload($room, $hh, UploadedFile::fake()->createWithContent('vieux.pdf', '%PDF'))->assertCreated();
        $this->travel(23)->hours();
        $this->upload($room, $hh, UploadedFile::fake()->createWithContent('recent.pdf', '%PDF'))->assertCreated();
        Storage::disk('meet-files')->put('999/orphelin', 'x');
        touch(Storage::disk('meet-files')->path('999/orphelin'), now()->subHours(2)->getTimestamp());
        $this->travel(2)->hours();

        $this->artisan('zukomeet:fichiers')->assertSuccessful();
        $this->assertSame(['recent.pdf'], RoomFile::query()->pluck('name')->all());
        $this->assertCount(1, Storage::disk('meet-files')->allFiles());
        $this->assertFalse(Storage::disk('meet-files')->exists('999/orphelin'));
    }

    public function test_the_purge_is_scheduled_and_uploads_can_be_turned_off(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('zukomeet:fichiers')->assertSuccessful();

        config(['zukomeet.files.enabled' => false]);
        $room = $this->room();
        [, $h] = $this->enter($room, 'Awa', true);
        $this->upload($room, $h, UploadedFile::fake()->createWithContent('a.pdf', '%PDF'))->assertNotFound();
    }
}
