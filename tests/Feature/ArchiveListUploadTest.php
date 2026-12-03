<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\ArchiveListController;
use App\Jobs\EmbedArchive;
use App\Models\ArchivedDocument;
use App\Models\CapstoneExpert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Concerns\BuildsChecklists;
use Tests\TestCase;

/**
 * Upload List on Archived Capstones: many archived capstones from one Excel
 * or CSV. It checks the list first and only adds; a title already in the
 * archive is skipped, never changed, and each one added gets its embedding
 * for the duplication checker, the same as one added by hand.
 */
class ArchiveListUploadTest extends TestCase
{
    use BuildsChecklists;
    use RefreshDatabase;

    private const HEADINGS = ['Title', 'Proponents', 'School Year', 'Program', 'Abstract'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs($this->capsaFor(), 'expert');
    }

    /** @param  list<list<mixed>>  $rows */
    private function xlsx(array $rows, array $headings = self::HEADINGS): UploadedFile
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->fromArray([$headings, ...$rows], null, 'A1');
        $path = tempnam(sys_get_temp_dir(), 'list').'.xlsx';
        (new Xlsx($book))->save($path);

        return new UploadedFile($path, 'list.xlsx', null, null, true);
    }

    private function upload(UploadedFile $file, bool $dryRun = false)
    {
        return $this->post(route('api.admin.archive.lists.store'), ['file' => $file] + ($dryRun ? ['dry_run' => 1] : []), ['Accept' => 'application/json']);
    }

    public function test_checking_the_list_says_what_would_be_added_and_writes_nothing(): void
    {
        ArchivedDocument::create(['title' => 'Clinic Queue System', 'academic_year' => 2023, 'program' => 'BSIT', 'file_path' => '']);

        $res = $this->upload($this->xlsx([
            ['Library Seat Reservation App', 'Cruz, A., Reyes, B.', '2024-2025', 'BSCS', 'Students reserve seats.'],
            ['  clinic queue system. ', '', '2024', 'BSIT', ''],
            ['Farm Price Board', '', '2022-2023', 'BSXX', ''],
            ['Tricycle Fare Calculator', '', '', 'BSIT', ''],
            ['', 'Nobody', '2024', 'BSIT', ''],
            ['Library Seat Reservation App', '', '2024-2025', 'BSCS', ''],
        ]), true)->assertOk();

        $this->assertSame(1, $res->json('add'));
        $this->assertSame(5, $res->json('skip'));
        $this->assertSame(
            [
                [2, 'add', null],
                [3, 'skip', 'Already in the archive'],
                [4, 'skip', "'BSXX' is not a program (use BSIT, BSCS, BSIS, BLIS)"],
                [5, 'skip', 'No school year'],
                [6, 'skip', 'No title'],
                [7, 'skip', 'Listed twice in this file (row 2)'],
            ],
            collect($res->json('rows'))->map(fn ($r) => [$r['row'], $r['action'], $r['reason']])->all()
        );
        $this->assertSame('2024–2025', $res->json('rows.0.school_year'));

        $this->assertSame(1, ArchivedDocument::count(), 'a check writes nothing');
        Bus::assertNotDispatched(EmbedArchive::class);
    }

    public function test_uploading_adds_each_new_capstone_with_its_embedding_and_tags(): void
    {
        $kept = ArchivedDocument::create(['title' => 'Clinic Queue System', 'abstract' => 'Kept as it was.', 'academic_year' => 2023, 'program' => 'BSIT', 'file_path' => '']);

        $res = $this->upload($this->xlsx([
            ['Library Seat Reservation App', 'Cruz, A., Reyes, B.', 'S.Y. 2024–2025', 'bscs', 'A mobile app where students reserve library seats.'],
            ['Barangay Health Records Portal', '', 2023, 'BSIT', ''],
            ['Clinic Queue System', 'Someone Else', '2025-2026', 'BSIS', 'Would overwrite.'],
        ]))->assertOk()->assertJson(['added' => 2, 'skipped' => 1, 'message' => '2 capstones added to the archive.']);

        $library = ArchivedDocument::where('title', 'Library Seat Reservation App')->firstOrFail();
        $this->assertSame('Cruz, A., Reyes, B.', $library->authors);
        $this->assertSame(2024, (int) $library->academic_year);
        $this->assertSame('BSCS', $library->program);
        $this->assertSame('A mobile app where students reserve library seats.', $library->abstract);
        $this->assertTrue(ArchivedDocument::published()->whereKey($library->archived_id)->exists(), 'in the archive right away');
        $this->assertTrue($library->tags()->exists(), 'tagged by what its title and abstract suggest');

        $health = ArchivedDocument::where('title', 'Barangay Health Records Portal')->firstOrFail();
        $this->assertSame(2023, (int) $health->academic_year, 'an Excel number reads as the year');
        $this->assertNull($health->authors);

        $this->assertSame('Kept as it was.', $kept->fresh()->abstract, 'nothing already in the archive changes');
        $this->assertSame(3, ArchivedDocument::count());

        foreach ([$library, $health] as $archive) {
            Bus::assertDispatched(EmbedArchive::class, fn ($job) => $job->archiveId === $archive->archived_id);
        }
        Bus::assertDispatchedTimes(EmbedArchive::class, 2);
    }

    public function test_a_csv_from_excel_is_read_too(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'list').'.csv';
        file_put_contents($path, "Title,Proponents,School Year,Program,Abstract\n\"Peña Water Refill Tracker\",\"Peña, J.\",2024-2025,BSIS,\"Tracks refills, by barangay.\"\n");

        $this->upload(new UploadedFile($path, 'list.csv', 'text/csv', null, true))->assertOk()->assertJson(['added' => 1]);

        $this->assertSame('Tracks refills, by barangay.', ArchivedDocument::where('title', 'Peña Water Refill Tracker')->value('abstract'));
    }

    public function test_a_list_without_the_needed_columns_or_rows_is_refused(): void
    {
        $this->upload($this->xlsx([['Something', 'BSIT']], ['Name', 'Program']))
            ->assertStatus(422)->assertJson(['message' => "The list needs 'Title', 'School Year' and 'Program' columns. Download the template to see them."]);

        $this->upload($this->xlsx([]))->assertStatus(422)->assertJson(['message' => 'The list has no capstones under its headings.']);

        $this->upload(UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf'))
            ->assertStatus(422)->assertJsonValidationErrors('file');

        $tooMany = array_fill(0, ArchiveListController::MAX_ROWS + 1, ['A title', '', '2024', 'BSIT', '']);
        $this->upload($this->xlsx($tooMany))->assertStatus(422)->assertJsonFragment(['message' => 'The list has '.(ArchiveListController::MAX_ROWS + 1).' rows. Upload at most '.ArchiveListController::MAX_ROWS.' at a time.']);

        $this->assertSame(0, ArchivedDocument::count());
    }

    /**
     * Copying one archive into another: Download List on one, Upload List on
     * the other. Only what the other is missing is added; what it already has
     * stays as it is there.
     */
    public function test_download_list_then_upload_list_adds_only_what_the_other_archive_is_missing(): void
    {
        ArchivedDocument::create(['title' => 'Clinic Queue System', 'authors' => 'Cruz, A.', 'abstract' => 'Queues patients.', 'academic_year' => 2023, 'program' => 'BSIT', 'file_path' => '']);
        ArchivedDocument::create(['title' => '=Formula Looking Title', 'abstract' => 'Stays text.', 'academic_year' => 2024, 'program' => 'BSCS', 'file_path' => '']);
        ArchivedDocument::create(['title' => 'Waiting Entry', 'academic_year' => 2025, 'program' => 'BSIT', 'file_path' => '', 'submission_status' => ArchivedDocument::PENDING]);

        $download = $this->get(route('api.admin.archive.lists.index'))->assertOk();
        $this->assertStringStartsWith('attachment; filename="Archived Capstones ', $download->headers->get('Content-Disposition'));
        $sheet = IOFactory::load($download->getFile()->getPathname())->getActiveSheet()->toArray();

        $this->assertSame(self::HEADINGS, $sheet[0]);
        $this->assertSame(['=Formula Looking Title', null, '2024-2025', 'BSCS', 'Stays text.'], $sheet[1], 'newest first, written as text; a blank cell reads back empty');
        $this->assertSame(['Clinic Queue System', 'Cruz, A.', '2023-2024', 'BSIT', 'Queues patients.'], $sheet[2]);
        $this->assertCount(3, $sheet, 'an entry still waiting for the CaPSA/TSA is not in the archive yet');

        // The other copy: it has the clinic study, with its own abstract, and not the other one.
        $copy = tempnam(sys_get_temp_dir(), 'copy').'.xlsx';
        copy($download->getFile()->getPathname(), $copy);
        ArchivedDocument::where('title', '=Formula Looking Title')->delete();
        ArchivedDocument::where('title', 'Clinic Queue System')->update(['abstract' => 'Their own abstract.']);

        $this->upload(new UploadedFile($copy, 'archive.xlsx', null, null, true))->assertOk()->assertJson(['added' => 1, 'skipped' => 1]);

        $this->assertSame('Stays text.', ArchivedDocument::where('title', '=Formula Looking Title')->value('abstract'));
        $this->assertSame('Their own abstract.', ArchivedDocument::where('title', 'Clinic Queue System')->value('abstract'), 'what it had is kept');
        $this->assertSame(1, ArchivedDocument::where('title', 'Clinic Queue System')->count());
    }

    public function test_the_template_downloads_with_the_columns_it_reads(): void
    {
        $res = $this->get(route('api.admin.archive.lists.template'))->assertOk()->assertDownload('Archived Capstones Template.xlsx');

        $book = IOFactory::load($res->getFile()->getPathname());
        $this->assertSame(self::HEADINGS, $book->getActiveSheet()->rangeToArray('A1:E1')[0]);
    }

    public function test_the_archive_page_offers_it_and_only_staff_who_keep_the_archive_can_use_it(): void
    {
        $this->get(route('capsa.archive'))->assertOk()
            ->assertSee('id="archive-list-btn"', false)
            ->assertSee('Upload List')
            ->assertSee('Download List')
            ->assertSee(route('api.admin.archive.lists.index'), false)
            ->assertSee(route('api.admin.archive.lists.template'), false);

        $expert = CapstoneExpert::factory()->create(['approved_status' => true]);
        $this->actingAs($expert, 'expert');
        $this->upload($this->xlsx([['A title', '', '2024', 'BSIT', '']]))->assertForbidden();
        $this->assertSame(0, ArchivedDocument::count());
    }
}
