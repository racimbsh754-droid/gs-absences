<?php
require_once "config/database.php";
require_once "vendor/autoload.php";

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

$database = new Database();
$db = $database->getConnection();

// Récupérer les spécialités
$query_specialites = "SELECT * FROM specialites ORDER BY id";
$stmt_specialites = $db->prepare($query_specialites);
$stmt_specialites->execute();
$specialites = $stmt_specialites->fetchAll(PDO::FETCH_ASSOC);

// Créer le fichier Excel modèle
$spreadsheet = new Spreadsheet();
$sheet = $spreadsheet->getActiveSheet();

// En-têtes
$sheet->setCellValue('A1', 'Nom');
$sheet->setCellValue('B1', 'Prénom');
$sheet->setCellValue('C1', 'Spécialité_ID');
$sheet->setCellValue('D1', 'Année_étude_ID');
$sheet->setCellValue('E1', 'Email');

// Exemples de données
$sheet->setCellValue('A2', 'Dupont');
$sheet->setCellValue('B2', 'Jean');
$sheet->setCellValue('C2', '1');
$sheet->setCellValue('D2', '2');
$sheet->setCellValue('E2', 'jean.dupont@email.com');

$sheet->setCellValue('A3', 'Martin');
$sheet->setCellValue('B3', 'Marie');
$sheet->setCellValue('C3', '2');
$sheet->setCellValue('D3', '1');
$sheet->setCellValue('E3', 'marie.martin@email.com');

// Style pour les en-têtes
$sheet->getStyle('A1:E1')->getFont()->setBold(true);

// Auto-size columns
foreach(range('A','E') as $column) {
    $sheet->getColumnDimension($column)->setAutoSize(true);
}

// Ajouter une feuille avec les spécialités disponibles
$sheet2 = $spreadsheet->createSheet();
$sheet2->setTitle('Spécialités');
$sheet2->setCellValue('A1', 'ID');
$sheet2->setCellValue('B1', 'Nom de la spécialité');

$row = 2;
foreach($specialites as $specialite) {
    $sheet2->setCellValue('A'.$row, $specialite['id']);
    $sheet2->setCellValue('B'.$row, $specialite['nom']);
    $row++;
}

$sheet2->getStyle('A1:B1')->getFont()->setBold(true);
$sheet2->getColumnDimension('A')->setAutoSize(true);
$sheet2->getColumnDimension('B')->setAutoSize(true);

// Revenir à la première feuille
$spreadsheet->setActiveSheetIndex(0);

// Envoyer le fichier
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment;filename="modele_import_etudiants.xlsx"');
header('Cache-Control: max-age=0');

$writer = new Xlsx($spreadsheet);
$writer->save('php://output');
exit;