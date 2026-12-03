<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\EmbedArchive;
use App\Models\ArchivedDocTag;
use App\Models\ArchivedDocument;
use App\Support\ArchiveTagGuesser;
use App\Support\SpreadsheetFile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Many archived capstones at once, from one Excel or CSV list, on Archived
 * Capstones. "Add Capstone" stays for one at a time. Download List writes the
 * whole archive in the same columns, so one copy of CapsTrack's archive can
 * be added to another's without touching what that one already has.
 *
 * The list only adds. Nothing already in the archive is changed or removed:
 * a title that is already there is skipped and said so. Each one added gets
 * its embedding in the background, the same as one added by hand, so the
 * duplication checker compares against it once that is done.
 *
 * One address does both steps. With dry_run the list is read and the
 * answer says what would be added and skipped, writing nothing; without it
 * the same reading is written. Both go through read(), so the check and the
 * upload cannot disagree.
 */
class ArchiveListController extends Controller
{
    /** The headings the template writes, in the order it writes them. */
    private const TEMPLATE_HEADINGS = ['Title', 'Proponents', 'School Year', 'Program', 'Abstract'];

    private const PROGRAMS = ['BSIT', 'BSCS', 'BSIS', 'BLIS'];

    /** A list longer than this is refused, rather than half-read. */
    public const MAX_ROWS = 1000;

    /**
     * Reads the list, then adds what it can, or with dry_run only says what it would add.
     */
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xls,csv,txt', 'max:10240'],
            'dry_run' => ['sometimes', 'boolean'],
        ], [
            'file.mimes' => 'Upload the list as an Excel file (.xlsx) or a CSV.',
        ]);

        $read = $this->read($request->file('file')->getRealPath());

        if ($read['refused'] !== null) {
            return response()->json(['success' => false, 'message' => $read['refused']], 422);
        }

        $adding = array_values(array_filter($read['rows'], fn (array $row) => $row['action'] === 'add'));

        if ($request->boolean('dry_run')) {
            return response()->json([
                'success' => true,
                'rows' => $read['rows'],
                'add' => count($adding),
                'skip' => count($read['rows']) - count($adding),
            ]);
        }

        $ids = DB::transaction(fn () => array_map(fn (array $row) => $this->add($row), $adding));

        // After the rows are saved, so the job finds every one of them.
        foreach ($ids as $id) {
            EmbedArchive::dispatch($id);
        }

        return response()->json([
            'success' => true,
            'added' => count($ids),
            'skipped' => count($read['rows']) - count($ids),
            'message' => count($ids).' '.(count($ids) === 1 ? 'capstone' : 'capstones').' added to the archive.',
        ]);
    }

    /**
     * The whole archive as a list, in the same columns Upload List reads.
     *
     * The way to copy the archive from one copy of CapsTrack to another -
     * a laptop to the live server - without touching the data already on the
     * other side: download it here, upload it there. Upload List only adds,
     * and skips every title the other archive already has.
     */
    public function index(): BinaryFileResponse
    {
        $rows = ArchivedDocument::published()
            ->orderByDesc('academic_year')
            ->orderBy('title')
            ->get(['title', 'authors', 'academic_year', 'program', 'abstract'])
            ->map(fn (ArchivedDocument $a) => [
                $a->title,
                (string) $a->authors,
                $a->academic_year ? $a->academic_year.'-'.((int) $a->academic_year + 1) : '',
                (string) $a->program,
                (string) $a->abstract,
            ])->all();

        $path = $this->workbook($rows);

        return response()->download($path, 'Archived Capstones '.now()->format('Y-m-d').'.xlsx')->deleteFileAfterSend();
    }

    /** The list as it should be filled in, with two examples. */
    public function template(): BinaryFileResponse
    {
        $path = $this->workbook([
            ['Clinic Queue Management System for CSPC', 'Dela Cruz, J., Santos, M., Reyes, A.', '2024-2025', 'BSIT', 'This study developed a web-based queue system for the campus clinic.'],
            // Proponents and Abstract may be left blank; the abstract is what the duplication checker reads besides the title.
            ['Library Seat Reservation App', '', '2023-2024', 'BSCS', ''],
        ]);

        return response()->download($path, 'Archived Capstones Template.xlsx')->deleteFileAfterSend();
    }

    /**
     * A workbook in the columns Upload List reads, saved to a temporary file.
     *
     * @param  list<list<string>>  $rows
     */
    private function workbook(array $rows): string
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Archived Capstones');

        $sheet->fromArray([self::TEMPLATE_HEADINGS], null, 'A1');
        // Written as text, so a title like "=Smart..." stays a title and not a formula.
        foreach ($rows as $r => $row) {
            foreach ($row as $c => $value) {
                $sheet->setCellValueExplicit([$c + 1, $r + 2], (string) $value, DataType::TYPE_STRING);
            }
        }

        $sheet->getStyle('A1:E1')->getFont()->setBold(true);
        foreach (['A' => 45, 'B' => 35, 'C' => 14, 'D' => 10, 'E' => 70] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }

        $path = tempnam(sys_get_temp_dir(), 'archive').'.xlsx';
        (new Xlsx($book))->save($path);

        return $path;
    }

    /**
     * The list, read into rows. Nothing is written.
     *
     * @return array{rows: list<array{row: int, title: string, authors: ?string, academic_year: ?int, school_year: string, program: string, abstract: ?string, action: string, reason: ?string}>, refused: ?string}
     */
    private function read(string $path): array
    {
        try {
            $rows = SpreadsheetFile::load($path)->getActiveSheet()->toArray(null, true, false);
        } catch (\Throwable) {
            return ['rows' => [], 'refused' => 'The file could not be opened. Save it as an Excel file (.xlsx) and try again.'];
        }

        $header = array_shift($rows) ?? [];
        $column = [];
        foreach ($header as $i => $label) {
            $column[mb_strtolower(trim((string) $label))] = $i;
        }

        $col = fn (string ...$names) => collect($names)->map(fn ($n) => $column[$n] ?? null)->first(fn ($i) => $i !== null);
        $titleCol = $col('title', 'capstone title');

        $authorsCol = $col('proponents', 'authors', 'author');
        $yearCol = $col('school year', 'academic year', 'year');
        $programCol = $col('program', 'course');

        // The archive keeps a title, a school year and a program for every capstone.
        if ($titleCol === null || $yearCol === null || $programCol === null) {
            return ['rows' => [], 'refused' => "The list needs 'Title', 'School Year' and 'Program' columns. Download the template to see them."];
        }
        $abstractCol = $col('abstract');

        $rows = array_filter($rows, fn ($row) => trim(implode('', array_map(fn ($cell) => (string) $cell, $row))) !== '');

        if (count($rows) > self::MAX_ROWS) {
            return ['rows' => [], 'refused' => 'The list has '.count($rows).' rows. Upload at most '.self::MAX_ROWS.' at a time.'];
        }

        // Titles already in the archive, published or waiting, compared the way a person would.
        $existing = ArchivedDocument::pluck('title')->mapWithKeys(fn ($t) => [self::key((string) $t) => true])->all();
        $seen = [];
        $out = [];

        foreach ($rows as $i => $row) {
            $text = fn (?int $index) => $index === null ? '' : trim(preg_replace('/\s+/u', ' ', (string) ($row[$index] ?? '')));
            $title = $text($titleCol);
            $program = strtoupper($text($programCol));
            [$year, $schoolYear] = self::year($text($yearCol));

            $entry = [
                'row' => $i + 2,
                'title' => $title,
                'authors' => $text($authorsCol) ?: null,
                'academic_year' => $year,
                'school_year' => $schoolYear,
                'program' => $program,
                'abstract' => ($abstractCol === null ? '' : trim((string) ($row[$abstractCol] ?? ''))) ?: null,
                'action' => 'add',
                'reason' => null,
            ];

            $reason = match (true) {
                $title === '' => 'No title',
                mb_strlen($title) > 255 => 'Title is longer than 255 characters',
                $program === '' => 'No program',
                ! in_array($program, self::PROGRAMS, true) => "'{$program}' is not a program (use ".implode(', ', self::PROGRAMS).')',
                $text($yearCol) === '' => 'No school year',
                $year === null => "'".$text($yearCol)."' is not a school year (write it like 2024-2025)",
                isset($existing[self::key($title)]) => 'Already in the archive',
                isset($seen[self::key($title)]) => 'Listed twice in this file (row '.$seen[self::key($title)].')',
                default => null,
            };

            if ($reason !== null) {
                $entry['action'] = 'skip';
                $entry['reason'] = $reason;
            } else {
                $seen[self::key($title)] = $entry['row'];
            }

            $out[] = $entry;
        }

        if ($out === []) {
            return ['rows' => [], 'refused' => 'The list has no capstones under its headings.'];
        }

        return ['rows' => $out, 'refused' => null];
    }

    /**
     * One row in the archive, tagged by what its title and abstract suggest,
     * the same as "Add Capstone" when no tag is picked.
     *
     * @param  array{title: string, authors: ?string, academic_year: int, program: string, abstract: ?string}  $row
     */
    private function add(array $row): int
    {
        $archive = ArchivedDocument::create([
            'title' => $row['title'],
            'authors' => $row['authors'],
            'academic_year' => $row['academic_year'],
            'program' => $row['program'],
            'abstract' => $row['abstract'],
            'file_path' => '',
        ]);

        $archive->tags()->sync(ArchivedDocTag::idsFor(ArchiveTagGuesser::guess($row['title'], $row['abstract'])));

        return $archive->archived_id;
    }

    /** A title as compared: case, spacing and punctuation at the ends do not make it a different study. */
    private static function key(string $title): string
    {
        return trim(mb_strtolower(preg_replace('/\s+/u', ' ', $title)), " \t.,;:");
    }

    /**
     * The school year's first year, as the archive keeps it, and how it is shown.
     * "2024-2025", "S.Y. 2024–2025", "2024" and an Excel number 2024 all read as 2024.
     *
     * @return array{0: ?int, 1: string}
     */
    private static function year(string $cell): array
    {
        if ($cell === '' || ! preg_match('/(19|20)\d{2}/', $cell, $match)) {
            return [null, ''];
        }

        $year = (int) $match[0];

        return [$year, $year.'–'.($year + 1)];
    }
}
