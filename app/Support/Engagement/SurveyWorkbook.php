<?php

namespace App\Support\Engagement;

use App\Models\Engagement\EngagementAnswer;
use App\Models\Engagement\EngagementCampaign;
use App\Models\Engagement\EngagementResponse;
use App\Models\Engagement\EngagementStatement;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * A campaign run outside HRMS: the questionnaire goes out as Excel (to build the Google Form / Jotform from), and
 * the form's response export comes back in. Columns are matched to statements by question text, so the form's
 * question titles must keep the statement wording ("Q3. …" prefixes and Google grid headers "Title [statement]"
 * are fine), and answers are the rating labels or 1 (Strongly Disagree) to 4 (Strongly Agree).
 */
class SurveyWorkbook
{
    /** Profile questions asked before the statements: response column => [question, stored value => answer shown]. */
    public const PROFILE = [
        'department_name' => ['Department', []],
        'gender' => ['Gender', ['male' => 'Male', 'female' => 'Female']],
        'age_band' => ['Age', ['<25' => 'Under 25', '25-34' => '25 - 34', '35-44' => '35 - 44', '45-54' => '45 - 54', '55+' => '55 and above']],
        'tenure_band' => ['Years of service', ['<1' => 'Less than 1 year', '1-2' => '1 - 2 years', '3-5' => '3 - 5 years', '6-10' => '6 - 10 years', '10+' => 'More than 10 years']],
    ];

    /** How a profile column is recognised in the form export (by its header, lower-cased). */
    private const PROFILE_HEADERS = [
        'department_name' => '/department|division|\bunit\b/',
        'gender' => '/gender|\bsex\b/',
        'age_band' => '/\bage\b/',
        'tenure_band' => '/service|tenure|years with/',
    ];

    public const COMMENT = 'Any comments or suggestions to make this a better place to work?';

    private const COMMENT_HEADERS = '/comment|suggest|feedback|remark/';

    /**
     * Sheet 1 lists every question with its answer options; sheet 2 is the response layout the import reads.
     */
    public static function questionnaire(EngagementCampaign $campaign): StreamedResponse
    {
        $statements = self::statements($campaign);
        $ratings = implode(' / ', EngagementAnswer::RATINGS);
        $rows = [[__('No.'), __('Section'), __('Question'), __('Answer type'), __('Answer options')]];

        foreach (array_values(self::PROFILE) as $index => [$question, $options]) {
            $rows[] = ['P'.($index + 1), __('About you'), __($question), $options ? __('Single choice') : __('Short answer'), implode(' / ', array_map(__(...), $options))];
        }

        foreach ($statements as $index => $statement) {
            $rows[] = ['Q'.($index + 1), $statement->element->name ?? __('Overall engagement'), $statement->text, __('Single choice'), $ratings];
        }

        $rows[] = ['C1', __('Your voice'), __(self::COMMENT), __('Paragraph (optional)'), ''];

        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle(__('Questionnaire'));
        $sheet->fromArray($rows, strictNullComparison: true);
        $sheet->getStyle('1:1')->getFont()->setBold(true);
        $sheet->getColumnDimension('A')->setWidth(7);
        $sheet->getColumnDimension('B')->setWidth(24);
        $sheet->getColumnDimension('C')->setWidth(70);
        $sheet->getColumnDimension('D')->setWidth(20);
        $sheet->getColumnDimension('E')->setWidth(55);
        $sheet->getStyle('C:E')->getAlignment()->setWrapText(true);
        $sheet->freezePane('A2');

        $responses = $book->createSheet()->setTitle(__('Responses'));
        $responses->fromArray([[
            ...array_map(fn (array $profile) => __($profile[0]), array_values(self::PROFILE)),
            ...$statements->map(fn (EngagementStatement $statement, int $index) => 'Q'.($index + 1).'. '.$statement->text)->all(),
            __(self::COMMENT),
        ]]);
        $responses->getStyle('1:1')->getFont()->setBold(true);

        return response()->streamDownload(
            fn () => (new Xlsx($book))->save('php://output'),
            'questionnaire-'.Str::slug($campaign->name).'.xlsx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }

    /**
     * Replace the campaign's imported responses with the rows of the form export. Rows with a missing or unknown
     * answer are skipped and reported; a file without a column for every statement is refused.
     *
     * @return array{imported: int, skipped: list<array{row: int, errors: list<string>}>}
     */
    public static function import(EngagementCampaign $campaign, UploadedFile $file): array
    {
        try {
            $rows = IOFactory::load($file->getRealPath(), IReader::READ_DATA_ONLY, [ucfirst(strtolower($file->getClientOriginalExtension()))])
                ->getActiveSheet()->toArray(null, false, true, false);
        } catch (Throwable) {
            throw ValidationException::withMessages(['file' => __('The file could not be read. Upload the .xlsx or .csv export of the form.')]);
        }

        $headers = array_map(fn ($header) => trim((string) $header), array_shift($rows) ?? []);
        $statements = self::statements($campaign);
        $columns = [];
        $missing = [];

        foreach ($statements as $index => $statement) {
            $column = array_find_key($headers, fn (string $header) => self::key(self::questionOf($header)) === self::key($statement->text) || self::key($header) === 'q'.($index + 1));
            $column === null ? $missing[] = 'Q'.($index + 1).' "'.Str::limit($statement->text, 60).'"' : $columns[$statement->id] = $column;
        }

        if ($missing) {
            throw ValidationException::withMessages(['file' => __('No column matches :questions. Keep the questionnaire wording in the form.', ['questions' => implode(', ', $missing)])]);
        }

        $others = array_diff_key($headers, array_flip($columns));
        $profile = array_filter(array_map(fn (string $pattern) => array_find_key($others, fn (string $header) => preg_match($pattern, mb_strtolower($header)) === 1), self::PROFILE_HEADERS), fn ($column) => $column !== null);
        $comments = array_keys(array_filter($others, fn (string $header) => preg_match(self::COMMENT_HEADERS, mb_strtolower($header)) === 1));
        $numbers = $statements->mapWithKeys(fn (EngagementStatement $statement, int $index) => [$statement->id => $index + 1]);

        $responses = [];
        $skipped = [];

        foreach ($rows as $index => $row) {
            $cells = array_map(fn ($value) => trim((string) $value), $row);

            if (implode('', $cells) === '') {
                continue;
            }

            $ratings = [];
            $errors = [];

            foreach ($columns as $statementId => $column) {
                $answer = $cells[$column] ?? '';
                $ratings[$statementId] = self::rating($answer);

                if ($ratings[$statementId] === null) {
                    $errors[] = $answer === ''
                        ? __('Q:no is not answered.', ['no' => $numbers[$statementId]])
                        : __('Q:no ":answer" is not one of the answers.', ['no' => $numbers[$statementId], 'answer' => Str::limit($answer, 30)]);
                }
            }

            if ($errors) {
                $skipped[] = ['row' => $index + 2, 'errors' => $errors];

                continue;
            }

            $comment = implode("\n", array_filter(array_map(fn (int|string $column) => $cells[$column] ?? '', $comments)));
            $responses[] = [
                'profile' => array_map(fn (int|string $column) => $cells[$column] ?? '', $profile),
                'comment' => $comment === '' ? null : Str::limit($comment, 5000, ''),
                'ratings' => array_filter($ratings, fn (?int $rating) => $rating !== null),
            ];
        }

        if ($responses) {
            DB::transaction(function () use ($campaign, $responses) {
                $campaign->responses()->whereNull('employee_id')->delete();

                foreach ($responses as $imported) {
                    $response = $campaign->responses()->create([
                        ...collect($imported['profile'])->map(fn (string $value, string $field) => self::profileValue($field, $value))->all(),
                        'comment' => $imported['comment'],
                    ]);
                    EngagementAnswer::insert(collect($imported['ratings'])->map(fn (int $rating, int $statementId) => [
                        'engagement_response_id' => $response->id,
                        'engagement_statement_id' => $statementId,
                        'rating' => $rating,
                    ])->values()->all());
                }
            });
        }

        return ['imported' => count($responses), 'skipped' => $skipped];
    }

    /**
     * @return Collection<int, EngagementStatement>
     */
    private static function statements(EngagementCampaign $campaign): Collection
    {
        return $campaign->statements()->with('element:id,name')->get(['engagement_statements.id', 'engagement_statements.text', 'engagement_statements.engagement_element_id'])->values();
    }

    /**
     * The statement part of a header: Google grid headers are "Title [statement]"; a "Q3." prefix is dropped.
     */
    private static function questionOf(string $header): string
    {
        $question = preg_match('/\[(.+)\]\s*$/u', $header, $match) ? $match[1] : $header;

        return (string) preg_replace('/^Q\d+\s*[.):\-]?\s*/i', '', $question);
    }

    /**
     * Text reduced to lower-case letters and digits, so punctuation, spacing and case don't matter.
     */
    private static function key(string $text): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($text));
    }

    private static function rating(string $answer): ?int
    {
        foreach (EngagementAnswer::RATINGS as $rating => $label) {
            if (in_array(self::key($answer), [self::key($label), (string) $rating], true)) {
                return $rating;
            }
        }

        return null;
    }

    /**
     * A profile answer as stored: the band or gender for one of the offered options (or a number of years),
     * the department as typed; anything unrecognised is left blank ("Not recorded" in the breakdown).
     */
    private static function profileValue(string $field, string $value): ?string
    {
        if ($value === '') {
            return null;
        }

        if ($field === 'department_name') {
            return Str::limit($value, 100, '');
        }

        foreach (self::PROFILE[$field][1] as $stored => $label) {
            if (self::key($value) === self::key($label) || str_replace(' ', '', $value) === $stored) {
                return $stored;
            }
        }

        return match (true) {
            $field === 'gender' => Str::limit(mb_strtolower($value), 20, ''),
            is_numeric($value) => EngagementResponse::bandFor($field, (int) $value),
            default => null,
        };
    }
}
