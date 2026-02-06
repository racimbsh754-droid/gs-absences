<?php
require_once "config/database.php";
require_once "vendor/autoload.php";

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

$database = new Database();
$db = $database->getConnection();

// Récupérer les paramètres de filtrage
$specialite_id = $_POST['specialite_id'] ?? '';
$annee_etude_id = $_POST['annee_etude_id'] ?? '';
$statut = $_POST['statut'] ?? '';

// Construire la requête avec filtres
$query = "SELECT e.*, s.nom as specialite_nom 
          FROM etudiants e 
          LEFT JOIN specialites s ON e.specialite_id = s.id 
          WHERE 1=1";

$params = [];

// Filtre par spécialité
if (!empty($specialite_id)) {
    $query .= " AND e.specialite_id = ?";
    $params[] = $specialite_id;
}

// Filtre par année d'étude
if (!empty($annee_etude_id)) {
    $query .= " AND e.annee_etude_id = ?";
    $params[] = $annee_etude_id;
}

// Filtre par statut
if ($statut === 'actif') {
    $query .= " AND e.est_radie = 0";
} elseif ($statut === 'radie') {
    $query .= " AND e.est_radie = 1";
}

$query .= " ORDER BY e.nom, e.prenom";

$stmt = $db->prepare($query);
$stmt->execute($params);
$etudiants = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Créer le fichier Excel
$spreadsheet = new Spreadsheet();
$sheet = $spreadsheet->getActiveSheet();

// Titre avec les filtres appliqués
$titre = "Liste des étudiants";
if (!empty($specialite_id) || !empty($annee_etude_id) || !empty($statut)) {
    $titre .= " (Filtrée)";
}

$sheet->setCellValue('A1', $titre);
$sheet->mergeCells('A1:H1');
$sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
$sheet->getStyle('A1')->getAlignment()->setHorizontal('center');

// En-têtes
$sheet->setCellValue('A3', 'Nom');
$sheet->setCellValue('B3', 'Prénom');
$sheet->setCellValue('C3', 'Spécialité_ID');
$sheet->setCellValue('D3', 'Année_étude_ID');
$sheet->setCellValue('E3', 'Email');
$sheet->setCellValue('F3', 'Matricule');
$sheet->setCellValue('G3', 'Spécialité');
$sheet->setCellValue('H3', 'Statut');

// Données
$ligne = 4;
foreach($etudiants as $etudiant) {
    $sheet->setCellValue('A'.$ligne, $etudiant['nom']);
    $sheet->setCellValue('B'.$ligne, $etudiant['prenom']);
    $sheet->setCellValue('C'.$ligne, $etudiant['specialite_id']);
    $sheet->setCellValue('D'.$ligne, $etudiant['annee_etude_id']);
    $sheet->setCellValue('E'.$ligne, $etudiant['email']);
    $sheet->setCellValue('F'.$ligne, $etudiant['matricule']);
    $sheet->setCellValue('G'.$ligne, $etudiant['specialite_nom']);
    $sheet->setCellValue('H'.$ligne, $etudiant['est_radie'] ? 'Radié' : 'Actif');
    $ligne++;
}

// Style pour les en-têtes
$sheet->getStyle('A3:H3')->getFont()->setBold(true);
$sheet->getStyle('A3:H3')->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setARGB('FFE6E6FA');

// Auto-size columns
foreach(range('A','H') as $column) {
    $sheet->getColumnDimension($column)->setAutoSize(true);
}

// Bordures
$sheet->getStyle('A3:H'.($ligne-1))->getBorders()->getAllBorders()->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN);

// Nom du fichier avec date
$date_export = date('Y-m-d_H-i');
$filename = "etudiants_export_{$date_export}.xlsx";

// Envoyer le fichier
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment;filename="' . $filename . '"');
header('Cache-Control: max-age=0');

$writer = new Xlsx($spreadsheet);
$writer->save('php://output');
exit;