<?php
// Activez l'affichage des erreurs
error_reporting(E_ALL);
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);

session_start();
require_once "config/database.php";
require_once "vendor/autoload.php";

use PhpOffice\PhpSpreadsheet\IOFactory;

if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_FILES['fichier_excel'])) {
    
    $database = new Database();
    $db = $database->getConnection();
    
    try {
        $fichier = $_FILES['fichier_excel']['tmp_name'];
        
        // Vérifier que le fichier a bien été uploadé
        if (!file_exists($fichier)) {
            throw new Exception("Le fichier n'a pas été uploadé correctement.");
        }
        
        $spreadsheet = IOFactory::load($fichier);
        $worksheet = $spreadsheet->getActiveSheet();
        $lignes = $worksheet->toArray();
        
        $ignorerPremiereLigne = isset($_POST['ignorer_premiere_ligne']);
        $compteur_nouveaux = 0;
        $compteur_maj = 0;
        $erreurs = [];
        
        foreach($lignes as $index => $ligne) {
            if($ignorerPremiereLigne && $index == 0) {
                continue;
            }
            
            // Vérifier que la ligne a au moins 4 colonnes
            if(count($ligne) < 4) {
                $erreurs[] = "Ligne " . ($index + 1) . ": Format incorrect - moins de 4 colonnes";
                continue;
            }
            
            // Vérifier les champs obligatoires
            $nom = trim($ligne[0] ?? '');
            $prenom = trim($ligne[1] ?? '');
            $specialite_id = isset($ligne[2]) ? intval($ligne[2]) : 0;
            $annee_etude_id = isset($ligne[3]) ? intval($ligne[3]) : 0;
            $email = isset($ligne[4]) ? trim($ligne[4]) : null;
            
            // Validation des champs obligatoires
            if(empty($nom) || empty($prenom) || $specialite_id <= 0 || $annee_etude_id <= 0) {
                $erreurs[] = "Ligne " . ($index + 1) . ": Champs obligatoires manquants ou invalides";
                continue;
            }
            
            // Vérifier que la spécialité existe
            $query_check_specialite = "SELECT id FROM specialites WHERE id = ?";
            $stmt_check_specialite = $db->prepare($query_check_specialite);
            $stmt_check_specialite->execute([$specialite_id]);
            $specialite_exists = $stmt_check_specialite->fetch(PDO::FETCH_ASSOC);
            
            if (!$specialite_exists) {
                $erreurs[] = "Ligne " . ($index + 1) . ": Spécialité ID $specialite_id n'existe pas";
                continue;
            }
            
            // Validation de l'email (optionnel)
            if (!empty($email) && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $erreurs[] = "Ligne " . ($index + 1) . ": Format d'email invalide - $email";
                continue;
            }
            
            try {
                // Vérifier si l'étudiant existe déjà (par nom, prénom, spécialité et année)
                $query_check_etudiant = "SELECT id, email, matricule FROM etudiants 
                                        WHERE nom = ? AND prenom = ? AND specialite_id = ? AND annee_etude_id = ?";
                $stmt_check_etudiant = $db->prepare($query_check_etudiant);
                $stmt_check_etudiant->execute([$nom, $prenom, $specialite_id, $annee_etude_id]);
                $etudiant_existant = $stmt_check_etudiant->fetch(PDO::FETCH_ASSOC);
                
                if ($etudiant_existant) {
                    // L'étudiant existe déjà - mise à jour de l'email si fourni
                    if (!empty($email)) {
                        $query_update = "UPDATE etudiants SET email = ? WHERE id = ?";
                        $stmt_update = $db->prepare($query_update);
                        $stmt_update->execute([$email, $etudiant_existant['id']]);
                        $compteur_maj++;
                    }
                    // Si pas d'email fourni, on ne fait rien
                } else {
                    // L'étudiant n'existe pas - création
                    $annee_courante = date('Y');
                    $query_count = "SELECT COUNT(*) as total FROM etudiants";
                    $stmt_count = $db->prepare($query_count);
                    $stmt_count->execute();
                    $result = $stmt_count->fetch(PDO::FETCH_ASSOC);
                    $numero_sequence = $result['total'] + 1;
                    $matricule = 'ETU' . $annee_courante . str_pad($numero_sequence, 4, '0', STR_PAD_LEFT);
                    
                    $query_insert = "INSERT INTO etudiants (matricule, nom, prenom, email, specialite_id, annee_etude_id, est_radie) 
                                    VALUES (?, ?, ?, ?, ?, ?, 0)";
                    $stmt_insert = $db->prepare($query_insert);
                    $stmt_insert->execute([
                        $matricule,
                        $nom,
                        $prenom,
                        $email,
                        $specialite_id,
                        $annee_etude_id
                    ]);
                    $compteur_nouveaux++;
                }
                
            } catch(Exception $e) {
                $erreur_msg = "Ligne " . ($index + 1) . ": " . $e->getMessage();
                $erreurs[] = $erreur_msg;
            }
        }
        
        // Préparer les messages de résultat
        $messages = [];
        if ($compteur_nouveaux > 0) {
            $messages[] = "$compteur_nouveaux nouveaux étudiants créés";
        }
        if ($compteur_maj > 0) {
            $messages[] = "$compteur_maj étudiants mis à jour (emails ajoutés)";
        }
        
        if (!empty($messages)) {
            $_SESSION['success_message'] = implode(" et ", $messages) . " avec succès!";
        }
        
        if (!empty($erreurs)) {
            $error_message = "Certaines lignes n'ont pas pu être traitées:<br>" . implode("<br>", array_slice($erreurs, 0, 10));
            if (count($erreurs) > 10) {
                $error_message .= "<br>... et " . (count($erreurs) - 10) . " autres erreurs";
            }
            $_SESSION['error_message'] = $error_message;
        }
        
        if ($compteur_nouveaux == 0 && $compteur_maj == 0 && empty($erreurs)) {
            $_SESSION['error_message'] = "Aucun étudiant traité. Vérifiez le format de votre fichier Excel.";
        }
        
    } catch(Exception $e) {
        $_SESSION['error_message'] = "Erreur lors de l'import: " . $e->getMessage();
    }
    
} else {
    $_SESSION['error_message'] = "Aucun fichier n'a été uploadé.";
}

header("Location: gerer_absences.php");
exit();
?>