<?php
declare(strict_types=1);

/**
 * Builds the Excel sheets the onboarding form offers for download:
 *   api/onboarding/templates/{menu,service,product,plan}-template.xlsx
 * Sheet 1 has only the header row (the columns of the items import, with their labels, so an
 * uploaded sheet maps itself); sheet 2 shows two example rows. Run again after the columns of an
 * item type change:   php tools/build-onboarding-templates.php
 */
if (PHP_SAPI !== 'cli') {
    exit('CLI only.');
}
$_SERVER['HTTP_HOST'] = 'localhost';
require __DIR__ . '/../includes/bootstrap.php';

use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

/** Columns a client can fill; the rest (status, buttons, image links, SKU) stays with us. */
const CLIENT_COLUMNS = ['name', 'category', 'short_description', 'description', 'price', 'discount_price'];

$examples = [
    'menu'    => [['Paneer Butter Masala', 'Main Course', 'Cottage cheese in a creamy tomato gravy', '', '220', ''], ['Masala Dosa', 'Breakfast', 'Crisp dosa with potato filling', '', '90', '80']],
    'service' => [['Haircut', 'Hair', 'Wash, cut and blow-dry', '', '300', ''], ['Full body check-up', 'Health packages', 'Blood tests, ECG and doctor review', '', '1999', '1499']],
    'product' => [['Cotton Kurta', 'Clothing', 'Pure cotton, sizes S to XXL', '', '899', '749'], ['Gift Hamper', 'Gifts', 'Packed and ready to gift', '', '999', '']],
    'plan'    => [['Monthly', '', 'Good to start with', '', '1500', ''], ['Yearly', '', 'Best value', '', '11999', '9999']],
];

$dir = APP_ROOT . '/api/onboarding/templates';
if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
    exit("Could not create $dir\n");
}
$bold = (new Style())->setFontBold();

foreach ($examples as $type => $rows) {
    $columns = ItemCsv::columns($type);
    $keys = array_values(array_filter(array_keys($columns), fn ($k) => in_array($k, CLIENT_COLUMNS, true) || str_starts_with($k, 'extra_')));
    // Extras that are switches or internal are left out; text extras (weight, duration, speed …) stay.
    $extraDefs = array_column(Engine\ItemTypes::instance()->extra($type), null, 'name');
    $keys = array_values(array_filter($keys, fn ($k) => !str_starts_with($k, 'extra_') || in_array($extraDefs[substr($k, 6)]['type'] ?? '', ['text', 'textarea'], true)));
    $labels = array_map(fn ($k) => $columns[$k], $keys);

    $file = "$dir/$type-template.xlsx";
    $writer = new Writer();
    $writer->openToFile($file);
    $writer->getCurrentSheet()->setName('Fill this sheet');
    $writer->addRow(Row::fromValues($labels, $bold));

    $writer->addNewSheetAndMakeItCurrent()->setName('Example');
    $writer->addRow(Row::fromValues($labels, $bold));
    foreach ($rows as $row) {
        $byKey = array_combine(CLIENT_COLUMNS, $row);
        $writer->addRow(Row::fromValues(array_map(fn ($k) => $byKey[$k] ?? '', $keys)));
    }
    $writer->close();

    // Check: what an upload of this file would be read as.
    try {
        ItemCsv::read($file, basename($file));
        $sheet1 = 'HAS DATA ROWS (the example must stay on sheet 2)';
    } catch (RuntimeException $e) {
        $sheet1 = 'empty, as it should be'; // "header row but no data rows": the importer reads sheet 1 only
    }
    $map = ItemCsv::guess($labels, $type);
    printf("%-8s %d columns, sheet 1 %s, mapped: %s%s\n", $type, count($labels), $sheet1, implode(', ', $map),
        in_array('', $map, true) ? '   <-- a header is NOT recognised' : '');
}
