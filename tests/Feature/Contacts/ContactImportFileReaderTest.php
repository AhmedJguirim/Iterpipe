<?php

use App\Exceptions\UnreadableImportFileException;
use App\Services\ContactImportFileReader;
use App\Support\CsvDialect;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use Spatie\SimpleExcel\SimpleExcelWriter;

beforeEach(function () {
    Storage::fake('local');
});

function readImportFile(string $storedPath): array
{
    $absolutePath = Storage::disk('local')->path($storedPath);

    return iterator_to_array((new ContactImportFileReader)->rows($absolutePath, pathinfo($storedPath, PATHINFO_EXTENSION)), false);
}

function storeImportFile(string $name, string $content): string
{
    $path = "contact-imports/{$name}";
    Storage::disk('local')->put($path, $content);

    return $path;
}

it('yields the same rows for csv and xlsx files', function (string $format) {
    $path = $format === 'csv'
        ? storeImportFile('rows.csv', "name,email,phone,tags\nJane,jane@example.com,123,VIP\nJohn,john@example.com,,\n")
        : makeXlsx([['name', 'email', 'phone', 'tags'], ['Jane', 'jane@example.com', '123', 'VIP'], ['John', 'john@example.com', '', '']]);

    expect(readImportFile($path))->toBe([
        ['name', 'email', 'phone', 'tags'],
        ['Jane', 'jane@example.com', '123', 'VIP'],
        ['John', 'john@example.com', '', ''],
    ]);
})->with(['csv', 'xlsx']);

it('strips a utf-8 bom from the first header of a csv', function () {
    $path = storeImportFile('bom.csv', "\xEF\xBB\xBFname,email\nJane,jane@example.com\n");

    expect(readImportFile($path)[0])->toBe(['name', 'email']);
});

it('normalizes excel cell types to strings', function () {
    $path = makeXlsx([['h1', 'h2', 'h3', 'h4', 'h5', 'h6'], [216555012, 2.5, 3.0, new DateTimeImmutable('1990-03-14'), true, null]]);

    expect(readImportFile($path)[1])->toBe(['216555012', '2.5', '3', '14-03-1990', '1', '']);
});

it('reads a number cell without float noise, and every other cell as before', function (mixed $value, string $expected) {
    $precision = ini_set('precision', '17');

    try {
        $path = makeXlsx([['h'], [$value]]);
    } finally {
        ini_set('precision', $precision);
    }

    expect(readImportFile($path)[1])->toBe([$expected]);
})->with([
    'decimal above a million' => [1250000.4, '1250000.4'],
    'negative decimal above a million' => [-1250000.4, '-1250000.4'],
    'many digits' => [96426078954.90997, '96426078954.90997'],
    'arithmetic noise of a formula, rounded as before' => [array_sum([0.1, 0.2]), '0.3'],
    'small decimal' => [0.00003345, '0.00003345'],
    'below ten decimals, as before' => [1.0E-12, '0'],
    'whole float' => [216555012.0, '216555012'],
    'very large whole number' => [1.0E15, '1000000000000000'],
    'whole float above the integer range' => [1.0E22, '10000000000000000000000'],
    'phone-like integer' => [33612345678, '33612345678'],
    'long id-like integer' => [9007199254740993, '9007199254740993'],
    'text with leading zeros' => ['0012345', '0012345'],
    'text that looks like a phone' => ['+33 6 12 34 56 78', '+33 6 12 34 56 78'],
    'text with float noise, as typed' => ['1250000.3999999999', '1250000.3999999999'],
    'date' => [new DateTimeImmutable('1990-03-14'), '14-03-1990'],
]);

it('reads the same number whatever the float precision settings of PHP are', function (string $precision) {
    $path = makeXlsx([['h1', 'h2'], [1250000.4, 0.00003345]]);
    $precisionBefore = ini_set('precision', $precision);
    $serializeBefore = ini_set('serialize_precision', $precision);

    try {
        $row = readImportFile($path)[1];
    } finally {
        ini_set('precision', $precisionBefore);
        ini_set('serialize_precision', $serializeBefore);
    }

    expect($row)->toBe(['1250000.4', '0.00003345']);
})->with(['3', '17']);

it('skips empty rows', function () {
    $path = makeXlsx([['name', 'email'], ['Jane', 'jane@example.com'], ['', ''], ['John', 'john@example.com']]);

    expect(readImportFile($path))->toBe([['name', 'email'], ['Jane', 'jane@example.com'], ['John', 'john@example.com']]);
});

it('skips blank lines of a csv', function () {
    $path = storeImportFile('blank.csv', "name,email\nJane,jane@example.com\n\n\nJohn,john@example.com\n");

    expect(readImportFile($path))->toHaveCount(3);
});

it('only reads the first sheet', function () {
    $path = makeXlsx([['name', 'email'], ['Jane', 'jane@example.com']], extraSheets: [[['other', 'rows'], ['x', 'y']]]);

    expect(readImportFile($path))->toBe([['name', 'email'], ['Jane', 'jane@example.com']]);
});

it('rejects unsupported or unreadable files', function (string $name, string $content) {
    $path = storeImportFile($name, $content);

    expect(fn () => readImportFile($path))->toThrow(UnreadableImportFileException::class);
})->with([
    'xls extension' => ['contacts.xls', 'whatever'],
    'text inside an xlsx' => ['contacts.xlsx', 'this is not a spreadsheet'],
]);

function dialectOfImportFile(string $content, string $name = 'dialect.csv'): CsvDialect
{
    $path = storeImportFile($name, $content);

    return (new ContactImportFileReader)->dialect(Storage::disk('local')->path($path), 'csv');
}

describe('the dialect of a csv file', function () {
    it('is read from the bytes', function (string $content, string $delimiter, string $encoding) {
        $dialect = dialectOfImportFile($content);

        expect($dialect->delimiter)->toBe($delimiter)
            ->and($dialect->encoding)->toBe($encoding);
    })->with([
        'comma, utf-8' => ["name,email\nAnn,a@x.test\n", ',', 'UTF-8'],
        'semicolon, utf-8' => ["name;email\nAnn;a@x.test\n", ';', 'UTF-8'],
        'semicolon, windows-1252' => [iconv('UTF-8', 'Windows-1252', "name;email;Taux (€)\nHélène;a@x.test;25,5\n"), ';', 'Windows-1252'],
        'semicolon after a byte order mark' => ["\xEF\xBB\xBFname;email\nAnn;a@x.test\n", ';', 'UTF-8'],
        'a byte order mark makes it utf-8 whatever follows' => ["\xEF\xBB\xBFname;email\nH\xE9l\xE8ne;a@x.test\n", ';', 'UTF-8'],
        'quoted semicolon in a comma file' => ["\"a;b\",email,phone\nx,y,z\n", ',', 'UTF-8'],
        'quoted comma in a semicolon file' => ["\"a,b,c\";email;phone\nx;y;z\n", ';', 'UTF-8'],
        'quoted header with a line break' => ["\"Notes\nmore\";email;phone\nx;y;z\n", ';', 'UTF-8'],
        'a doubled quote inside a quoted header' => ["\"say \"\"a;b;c\"\"\",email,phone\nx,y,z\n", ',', 'UTF-8'],
        'a tie stays a comma file' => ["name;email,phone\nx;y,z\n", ',', 'UTF-8'],
        'only the header line counts' => ["name,email\nAnn;a;b;c;d\n", ',', 'UTF-8'],
        'windows line breaks' => ["name;email\r\nAnn;a@x.test\r\n", ';', 'UTF-8'],
        'a single column' => ["name\nAnn\n", ',', 'UTF-8'],
        'an empty file' => ['', ',', 'UTF-8'],
        'binary bytes' => ["\x00\xFF\xFE\x80\x81", ',', 'Windows-1252'],
    ]);

    it('selects windows-1252 when invalid utf-8 only comes late in the file', function () {
        $lines = collect(range(1, 1000))->map(fn (int $number): string => "Person {$number};person{$number}@x.test")->implode("\n");
        $dialect = dialectOfImportFile("name;email\n{$lines}\n".iconv('UTF-8', 'Windows-1252', 'Société').";late@x.test\n");

        expect($dialect->delimiter)->toBe(';')
            ->and($dialect->encoding)->toBe('Windows-1252');
    });

    it('is the default one for an excel file', function () {
        $path = makeXlsx([['name', 'email']]);

        $dialect = (new ContactImportFileReader)->dialect(Storage::disk('local')->path($path), 'xlsx');

        expect($dialect->delimiter)->toBe(',')
            ->and($dialect->encoding)->toBe('UTF-8');
    });

    it('is the default one for a file that does not exist', function () {
        $dialect = (new ContactImportFileReader)->dialect(Storage::disk('local')->path('contact-imports/missing.csv'), 'csv');

        expect($dialect->delimiter)->toBe(',');
    });

    it('reads the rows of a windows-1252 file with semicolons', function () {
        $path = storeImportFile('french.csv', iconv('UTF-8', 'Windows-1252', "name;email;Taux (€)\n\"Hélène Dupré\";helene@x.test;\"25,5\"\n"));

        expect(readImportFile($path))->toBe([
            ['name', 'email', 'Taux (€)'],
            ['Hélène Dupré', 'helene@x.test', '25,5'],
        ]);
    });

    it('reads the rows of a utf-8 file with semicolons and keeps a quoted semicolon in its cell', function () {
        $path = storeImportFile('german.csv', "name;email;tags\nAnn;ann@x.test;\"VIP;Newsletter\"\n");

        expect(readImportFile($path))->toBe([
            ['name', 'email', 'tags'],
            ['Ann', 'ann@x.test', 'VIP;Newsletter'],
        ]);
    });
});

it('reads a text cell that starts with an equals sign as text', function () {
    $absolute = Storage::disk('local')->path('contact-imports/equals-text.xlsx');
    Storage::disk('local')->makeDirectory('contact-imports');

    $writer = SimpleExcelWriter::create($absolute)->noHeaderRow();
    $writer->addRow(new Row([
        new StringCell('name', null),
        new StringCell('=1+1', null),
    ]));
    $writer->close();

    expect(readImportFile('contact-imports/equals-text.xlsx'))->toBe([['name', '=1+1']]);
});

it('reads a formula with a stored result as that result', function () {
    $path = makeXlsx([['name', '=1+1']]);
    $absolute = Storage::disk('local')->path($path);

    $zip = new ZipArchive;
    $zip->open($absolute);
    $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
    $zip->addFromString('xl/worksheets/sheet1.xml', str_replace('<f>1+1</f>', '<f>1+1</f><v>2</v>', $sheet));
    $zip->close();

    expect($sheet)->toContain('<f>1+1</f>')
        ->and(readImportFile($path))->toBe([['name', '2']]);
});

it('removes NUL bytes from csv cells', function (string $content) {
    $rows = readImportFile(storeImportFile('nul.csv', $content));

    expect($rows)->toBe([['name', 'email'], ['AnnLee', 'ann@example.com']]);
})->with([
    'comma' => ["name,email\nAnn\0Lee,ann@example.com\n"],
    'semicolon' => ["name;email\nAnn\0Lee;ann@example.com\n"],
]);

describe('counting data rows against a limit', function () {
    it('counts only non-empty data rows, never the header or blank rows', function (string $format, int $dataRows, bool $expected) {
        $rows = [['name', 'email'], ['', '']];

        foreach (range(1, $dataRows) as $number) {
            $rows[] = ["P{$number}", "p{$number}@example.com"];
            $rows[] = ['', ''];
        }

        $path = $format === 'csv'
            ? storeImportFile('limit.csv', implode("\n", array_map(fn (array $row): string => implode(',', $row), $rows))."\n")
            : makeXlsx($rows);

        $absolutePath = Storage::disk('local')->path($path);

        expect((new ContactImportFileReader)->hasMoreDataRowsThan($absolutePath, $format, new CsvDialect, 3))->toBe($expected);
    })->with([
        'csv at the limit' => ['csv', 3, false],
        'csv over the limit' => ['csv', 4, true],
        'xlsx at the limit' => ['xlsx', 3, false],
        'xlsx over the limit' => ['xlsx', 4, true],
    ]);

    it('does not count a header-only file', function () {
        $path = Storage::disk('local')->path(storeImportFile('header-only.csv', "name,email\n"));

        expect((new ContactImportFileReader)->hasMoreDataRowsThan($path, 'csv', new CsvDialect, 0))->toBeFalse();
    });

    it('leaves an unreadable file to the import loop', function () {
        $path = Storage::disk('local')->path(storeImportFile('broken.xlsx', 'not a zip'));

        expect((new ContactImportFileReader)->hasMoreDataRowsThan($path, 'xlsx', new CsvDialect, 3))->toBeFalse();
    });

    it('leaves an unsupported file type to the import loop', function () {
        $path = Storage::disk('local')->path(storeImportFile('macro.exe', "name\nAnn\n"));

        expect((new ContactImportFileReader)->hasMoreDataRowsThan($path, 'exe', new CsvDialect, 0))->toBeFalse();
    });

    it('goes through rows() so a reader that fails partway is caught', function () {
        $reader = new class extends ContactImportFileReader
        {
            public function rows(string $absolutePath, string $extension, ?CsvDialect $dialect = null): Generator
            {
                yield ['name'];
                yield ['Ann'];

                throw UnreadableImportFileException::unreadable(new RuntimeException('Corrupt file'));
            }
        };

        expect($reader->hasMoreDataRowsThan('ignored', 'csv', new CsvDialect, 5))->toBeFalse()
            ->and($reader->hasMoreDataRowsThan('ignored', 'csv', new CsvDialect, 0))->toBeTrue();
    });

    it('caps imports at 20,000 data rows', function () {
        expect(ContactImportFileReader::MAX_DATA_ROWS)->toBe(20000);
    });
});
