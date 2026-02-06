<?php
session_start();
require_once "config/database.php";

// Configuration PHPMailer
$phpmailer_available = false;
$smtp_config_ready = false;

try {
    if (file_exists('vendor/autoload.php')) {
        require_once 'vendor/autoload.php';
        $phpmailer_available = true;
        
        $mail = new PHPMailer\PHPMailer\PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = 'smtp.gmail.com';
        $mail->SMTPAuth = true;
        $mail->Username = 'paramedicalecne@gmail.com';
        $mail->Password = 'admp mtmf shno pggi';
        $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = 587;
        $mail->SMTPDebug = 0;
        
        $mail->CharSet = 'UTF-8';
        $mail->Encoding = 'base64';
        
        $mail->smtpConnect();
        $mail->smtpClose();
        $smtp_config_ready = true;
        error_log("✅ Configuration SMTP réussie");
        
    }
} catch (Exception $e) {
    error_log("❌ Configuration SMTP: " . $e->getMessage());
    $smtp_config_ready = false;
}

$database = new Database();
$db = $database->getConnection();

error_reporting(E_ALL);
ini_set('display_errors', 1);
ini_set('log_errors', 1);
ini_set('error_log', 'php_errors.log');

// Configuration email
$config_email_institut = [
    'smtp_host' => 'smtp.gmail.com',
    'smtp_port' => 587,
    'smtp_username' => 'paramedicalecne@gmail.com',
    'smtp_password' => 'admp mtmf shno pggi',
    'from_email' => 'paramedicalecne@gmail.com',
    'from_name' => 'Institut de Formation Paramédicale',
    'reply_to' => 'paramedicalecne@gmail.com',
    'directeur_email' => 'infspm25000@gmail.com'
];

// =============================================
// LOGIQUE CORRIGÉE : 1 JOUR = 1 ABSENCE
// =============================================

// 1. Créer la table d'historique si elle n'existe pas
function creerTableHistorique($db) {
    try {
        $checkTable = $db->query("SHOW TABLES LIKE 'avertissements_envoyes'");
        if ($checkTable->rowCount() == 0) {
            $sql = "CREATE TABLE avertissements_envoyes (
                id INT AUTO_INCREMENT PRIMARY KEY,
                etudiant_id INT NOT NULL,
                date_envoi DATETIME NOT NULL,
                periode_du DATE NOT NULL,
                periode_au DATE NOT NULL,
                nb_absences INT NOT NULL,
                type ENUM('avertissement', 'conseil') NOT NULL,
                numero_avertissement INT DEFAULT 1,
                cycle INT DEFAULT 1
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
            
            $db->query($sql);
            error_log("✅ Table avertissements_envoyes créée avec succès");
        }
        return true;
    } catch (PDOException $e) {
        error_log("❌ Erreur création table historique: " . $e->getMessage());
        return false;
    }
}

creerTableHistorique($db);

// 2. Fonction pour créer les colonnes de traitement
function creerColonnesTraitees($db) {
    try {
        $stmt = $db->query("SHOW COLUMNS FROM absences");
        $columns = $stmt->fetchAll(PDO::FETCH_COLUMN);
        
        if (!in_array('traite_pour_avertissement', $columns)) {
            $db->query("ALTER TABLE absences ADD COLUMN traite_pour_avertissement TINYINT(1) DEFAULT 0");
            error_log("✅ Colonne traite_pour_avertissement créée");
        }
        
        if (!in_array('traite_pour_conseil', $columns)) {
            $db->query("ALTER TABLE absences ADD COLUMN traite_pour_conseil TINYINT(1) DEFAULT 0");
            error_log("✅ Colonne traite_pour_conseil créée");
        }
        
        return true;
    } catch (PDOException $e) {
        error_log("Erreur création colonnes traitées: " . $e->getMessage());
        return false;
    }
}

creerColonnesTraitees($db);

// 3. Obtenir le cycle actuel
function getCycleActuel($db, $etudiant_id) {
    try {
        $query = "SELECT COALESCE(MAX(cycle), 0) as cycle_max 
                  FROM avertissements_envoyes 
                  WHERE etudiant_id = ?";
        $stmt = $db->prepare($query);
        $stmt->execute([$etudiant_id]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        
        $cycle = $result['cycle_max'] ?? 0;
        return $cycle;
    } catch (PDOException $e) {
        error_log("Erreur getCycleActuel: " . $e->getMessage());
        return 0;
    }
}

// 4. LOGIQUE CORRIGÉE : Compter les JOURS d'absence NON JUSTIFIÉES (1 jour = 1 absence)
function getJoursAbsenceNonJustifiees($db, $etudiant_id) {
    try {
        $query = "SELECT COUNT(DISTINCT DATE(date_absence)) as nb_jours
                  FROM absences 
                  WHERE etudiant_id = ?
                  AND est_justifie = 0
                  AND traite_pour_avertissement = 0";
        
        $stmt = $db->prepare($query);
        $stmt->execute([$etudiant_id]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        
        $nb_jours = $result['nb_jours'] ?? 0;
        error_log("📊 Étudiant $etudiant_id - Jours d'absence non justifiées: $nb_jours");
        return $nb_jours;
    } catch (PDOException $e) {
        error_log("Erreur getJoursAbsenceNonJustifiees: " . $e->getMessage());
        return 0;
    }
}

// 5. LOGIQUE CORRIGÉE : Compter les JOURS d'absence TOTALES (1 jour = 1 absence)
function getJoursAbsenceTotales($db, $etudiant_id) {
    try {
        $query = "SELECT COUNT(DISTINCT DATE(date_absence)) as nb_jours
                  FROM absences 
                  WHERE etudiant_id = ?
                  AND traite_pour_conseil = 0";
        
        $stmt = $db->prepare($query);
        $stmt->execute([$etudiant_id]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        
        $nb_jours = $result['nb_jours'] ?? 0;
        error_log("📊 Étudiant $etudiant_id - Jours d'absence totales: $nb_jours");
        return $nb_jours;
    } catch (PDOException $e) {
        error_log("Erreur getJoursAbsenceTotales: " . $e->getMessage());
        return 0;
    }
}

// 6. Récupérer les détails des JOURS d'absence pour avertissement (les 4 derniers jours)
function getJoursAbsenceDetailAvertissement($db, $etudiant_id) {
    try {
        $query = "SELECT 
                    DATE(a.date_absence) as date_jour,
                    GROUP_CONCAT(DISTINCT 
                        CASE 
                            WHEN a.periode_id = 1 THEN 'Matin'
                            WHEN a.periode_id = 2 THEN 'Après-midi'
                            ELSE 'Période ' || a.periode_id
                        END
                        ORDER BY a.periode_id SEPARATOR ' + '
                    ) as periodes,
                    MAX(a.est_justifie) as est_justifie,
                    CASE 
                        WHEN MAX(a.est_justifie) = 1 THEN 'Justifiée'
                        ELSE 'Non justifiée'
                    END as statut_justification
                  FROM absences a
                  WHERE a.etudiant_id = ?
                  AND a.est_justifie = 0
                  AND a.traite_pour_avertissement = 0
                  GROUP BY DATE(a.date_absence)
                  ORDER BY DATE(a.date_absence) DESC
                  LIMIT 4";
        
        $stmt = $db->prepare($query);
        $stmt->execute([$etudiant_id]);
        $result = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        error_log("📊 Détails jours absence avertissement - Étudiant: $etudiant_id, Count: " . count($result));
        return $result;
    } catch (PDOException $e) {
        error_log("❌ Erreur getJoursAbsenceDetailAvertissement: " . $e->getMessage());
        return [];
    }
}

// 7. Récupérer les détails des JOURS d'absence pour convocation (les 6 derniers jours)
function getJoursAbsenceDetailConseil($db, $etudiant_id) {
    try {
        $query = "SELECT 
                    DATE(a.date_absence) as date_jour,
                    GROUP_CONCAT(DISTINCT 
                        CASE 
                            WHEN a.periode_id = 1 THEN 'Matin'
                            WHEN a.periode_id = 2 THEN 'Après-midi'
                            ELSE 'Période ' || a.periode_id
                        END
                        ORDER BY a.periode_id SEPARATOR ' + '
                    ) as periodes,
                    MAX(a.est_justifie) as est_justifie,
                    CASE 
                        WHEN MAX(a.est_justifie) = 1 THEN 'Justifiée'
                        ELSE 'Non justifiée'
                    END as statut_justification
                  FROM absences a
                  WHERE a.etudiant_id = ?
                  AND a.traite_pour_conseil = 0
                  GROUP BY DATE(a.date_absence)
                  ORDER BY DATE(a.date_absence) DESC
                  LIMIT 6";
        
        $stmt = $db->prepare($query);
        $stmt->execute([$etudiant_id]);
        $result = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        error_log("📊 Détails jours absence convocation - Étudiant: $etudiant_id, Count: " . count($result));
        return $result;
    } catch (PDOException $e) {
        error_log("❌ Erreur getJoursAbsenceDetailConseil: " . $e->getMessage());
        return [];
    }
}

// 8. Récupérer les étudiants pour avertissement (4 JOURS d'absence non justifiées)
function getEtudiantsAvertissement($db) {
    try {
        $query = "SELECT e.id, e.matricule, e.nom, e.prenom, e.email, e.specialite_id, e.annee_etude_id 
                  FROM etudiants e 
                  WHERE e.est_radie = 0
                  ORDER BY e.nom, e.prenom";
        
        $stmt = $db->prepare($query);
        $stmt->execute();
        $etudiants = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        $resultats = [];
        
        foreach ($etudiants as $etudiant) {
            $etudiant_id = $etudiant['id'];
            
            // Vérifier d'abord les jours totaux (convocation prioritaire)
            $nb_jours_totales = getJoursAbsenceTotales($db, $etudiant_id);
            
            // Si moins de 6 jours totales, vérifier pour avertissement
            if ($nb_jours_totales < 6) {
                $nb_jours_non_justifiees = getJoursAbsenceNonJustifiees($db, $etudiant_id);
                
                if ($nb_jours_non_justifiees >= 4) {
                    $cycle_actuel = getCycleActuel($db, $etudiant_id);
                    
                    $query_num = "SELECT COUNT(*) as nb_avertissements 
                                  FROM avertissements_envoyes 
                                  WHERE etudiant_id = ? AND cycle = ? AND type = 'avertissement'";
                    $stmt_num = $db->prepare($query_num);
                    $stmt_num->execute([$etudiant_id, $cycle_actuel]);
                    $num_result = $stmt_num->fetch(PDO::FETCH_ASSOC);
                    
                    $etudiant['nb_jours_absence'] = $nb_jours_non_justifiees;
                    $etudiant['cycle_actuel'] = $cycle_actuel;
                    $etudiant['numero_avertissement'] = $num_result['nb_avertissements'] + 1;
                    $resultats[] = $etudiant;
                    
                    error_log("✅ Avertissement: {$etudiant['nom']} {$etudiant['prenom']} - $nb_jours_non_justifiees jours non justifiées");
                }
            } else {
                error_log("⏸️ Avertissement masqué: {$etudiant['nom']} {$etudiant['prenom']} - $nb_jours_totales jours totales (convocation prioritaire)");
            }
        }
        
        error_log("📋 Étudiants en avertissement: " . count($resultats));
        return $resultats;
    } catch (PDOException $e) {
        error_log("❌ Erreur getEtudiantsAvertissement: " . $e->getMessage());
        return [];
    }
}

// 9. Récupérer les étudiants pour convocation (6 JOURS d'absence totales)
function getEtudiantsConseil($db) {
    try {
        $query = "SELECT e.id, e.matricule, e.nom, e.prenom, e.email, e.specialite_id, e.annee_etude_id 
                  FROM etudiants e 
                  WHERE e.est_radie = 0
                  ORDER BY e.nom, e.prenom";
        
        $stmt = $db->prepare($query);
        $stmt->execute();
        $etudiants = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        $resultats = [];
        
        foreach ($etudiants as $etudiant) {
            $etudiant_id = $etudiant['id'];
            $nb_jours_totales = getJoursAbsenceTotales($db, $etudiant_id);
            
            if ($nb_jours_totales >= 6) {
                $cycle_actuel = getCycleActuel($db, $etudiant_id);
                
                // Compter les jours justifiés et non justifiés parmi les 6 derniers jours
                $query_details = "SELECT 
                                  COUNT(DISTINCT CASE WHEN a.est_justifie = 1 THEN DATE(a.date_absence) END) as jours_justifies,
                                  COUNT(DISTINCT CASE WHEN a.est_justifie = 0 THEN DATE(a.date_absence) END) as jours_non_justifies
                                  FROM absences a
                                  WHERE a.etudiant_id = ?
                                  AND a.traite_pour_conseil = 0";
                $stmt_details = $db->prepare($query_details);
                $stmt_details->execute([$etudiant_id]);
                $details_result = $stmt_details->fetch(PDO::FETCH_ASSOC);
                
                // Compter le nombre total de convocations
                $query_num = "SELECT COUNT(*) as nb_conseils_total 
                              FROM avertissements_envoyes 
                              WHERE etudiant_id = ? AND type = 'conseil'";
                $stmt_num = $db->prepare($query_num);
                $stmt_num->execute([$etudiant_id]);
                $num_result = $stmt_num->fetch(PDO::FETCH_ASSOC);
                
                $etudiant['nb_jours_total'] = $nb_jours_totales;
                $etudiant['nb_jours_justifies'] = $details_result['jours_justifies'] ?? 0;
                $etudiant['nb_jours_non_justifies'] = $details_result['jours_non_justifies'] ?? 0;
                $etudiant['cycle_actuel'] = $cycle_actuel;
                $etudiant['numero_conseil'] = ($num_result['nb_conseils_total'] ?? 0) + 1;
                $resultats[] = $etudiant;
                
                error_log("✅ Convocation: {$etudiant['nom']} {$etudiant['prenom']} - $nb_jours_totales jours totales");
            }
        }
        
        error_log("📋 Étudiants en convocation: " . count($resultats));
        return $resultats;
    } catch (PDOException $e) {
        error_log("❌ Erreur getEtudiantsConseil: " . $e->getMessage());
        return [];
    }
}

// 10. Enregistrer l'envoi d'avertissement
function enregistrerAvertissement($db, $etudiant_id, $nb_jours_absence, $numero_avertissement, $cycle_actuel) {
    try {
        $date_du = date('Y-m-d');
        $date_au = date('Y-m-d');
        
        $query = "INSERT INTO avertissements_envoyes 
                  (etudiant_id, date_envoi, periode_du, periode_au, nb_absences, type, numero_avertissement, cycle) 
                  VALUES (?, NOW(), ?, ?, ?, 'avertissement', ?, ?)";
        
        $stmt = $db->prepare($query);
        $result = $stmt->execute([
            $etudiant_id, 
            $date_du, 
            $date_au, 
            $nb_jours_absence, 
            $numero_avertissement, 
            $cycle_actuel
        ]);
        
        if ($result) {
            // Marquer les 4 derniers JOURS d'absence non justifiées comme traitées
            $query_update = "UPDATE absences 
                            SET traite_pour_avertissement = 1 
                            WHERE etudiant_id = ?
                            AND est_justifie = 0
                            AND traite_pour_avertissement = 0
                            AND DATE(date_absence) IN (
                                SELECT DISTINCT DATE(date_absence) 
                                FROM (
                                    SELECT a2.date_absence
                                    FROM absences a2
                                    WHERE a2.etudiant_id = ?
                                    AND a2.est_justifie = 0
                                    AND a2.traite_pour_avertissement = 0
                                    GROUP BY DATE(a2.date_absence)
                                    ORDER BY DATE(a2.date_absence) DESC
                                    LIMIT 4
                                ) as jours_a_traiter
                            )";
            $stmt_update = $db->prepare($query_update);
            $stmt_update->execute([$etudiant_id, $etudiant_id]);
            
            $count = $stmt_update->rowCount();
            error_log("✅ Jours marqués comme traités pour avertissement: $count");
            
            return true;
        }
        
        return false;
    } catch (PDOException $e) {
        error_log("❌ ERREUR enregistrerAvertissement: " . $e->getMessage());
        return false;
    }
}

// 11. Enregistrer l'envoi de convocation
function enregistrerConseil($db, $etudiant_id, $nb_jours_absence, $numero_conseil, $cycle_actuel) {
    try {
        $date_du = date('Y-m-d');
        $date_au = date('Y-m-d');
        
        $query = "INSERT INTO avertissements_envoyes 
                  (etudiant_id, date_envoi, periode_du, periode_au, nb_absences, type, numero_avertissement, cycle) 
                  VALUES (?, NOW(), ?, ?, ?, 'conseil', ?, ?)";
        
        $stmt = $db->prepare($query);
        $result = $stmt->execute([
            $etudiant_id, 
            $date_du, 
            $date_au, 
            $nb_jours_absence, 
            $numero_conseil, 
            $cycle_actuel
        ]);
        
        if ($result) {
            // Marquer les 6 derniers JOURS d'absence comme traitées pour convocation
            $query_update = "UPDATE absences 
                            SET traite_pour_conseil = 1 
                            WHERE etudiant_id = ?
                            AND traite_pour_conseil = 0
                            AND DATE(date_absence) IN (
                                SELECT DISTINCT DATE(date_absence) 
                                FROM (
                                    SELECT a2.date_absence
                                    FROM absences a2
                                    WHERE a2.etudiant_id = ?
                                    AND a2.traite_pour_conseil = 0
                                    GROUP BY DATE(a2.date_absence)
                                    ORDER BY DATE(a2.date_absence) DESC
                                    LIMIT 6
                                ) as jours_a_traiter
                            )";
            $stmt_update = $db->prepare($query_update);
            $stmt_update->execute([$etudiant_id, $etudiant_id]);
            
            $count = $stmt_update->rowCount();
            error_log("✅ Jours marqués comme traités pour convocation: $count");
            
            return true;
        }
        
        return false;
    } catch (PDOException $e) {
        error_log("❌ ERREUR enregistrerConseil: " . $e->getMessage());
        return false;
    }
}

// 12. Fonction pour envoyer des emails (inchangée)
function envoyerEmailPHPMailer($to, $subject, $message, $config) {
    try {
        $mail = new PHPMailer\PHPMailer\PHPMailer(true);
        
        $mail->isSMTP();
        $mail->Host = $config['smtp_host'];
        $mail->SMTPAuth = true;
        $mail->Username = $config['smtp_username'];
        $mail->Password = $config['smtp_password'];
        $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = $config['smtp_port'];
        $mail->SMTPDebug = 0;
        $mail->Timeout = 30;
        
        $mail->CharSet = 'UTF-8';
        $mail->Encoding = 'base64';
        
        $mail->setFrom($config['from_email'], $config['from_name']);
        
        if (is_array($to)) {
            foreach ($to as $recipient) {
                $mail->addAddress($recipient);
            }
        } else {
            $mail->addAddress($to);
        }
        
        $mail->addReplyTo($config['reply_to'], $config['from_name']);
        
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body = $message;
        $mail->AltBody = strip_tags($message);
        
        $mail->send();
        error_log("✅ Email envoyé à " . (is_array($to) ? implode(', ', $to) : $to));
        return true;
        
    } catch (Exception $e) {
        $error_msg = "❌ ERREUR PHPMailer: " . $e->getMessage();
        error_log($error_msg);
        return false;
    }
}

// 13. Envoyer email avertissement (adapté pour les jours)
function envoyerEmailAvertissement($db, $etudiant, $jours_details, $config, $numero_avertissement, $cycle_actuel) {
    $to_etudiant = $etudiant['email'] ?? null;
    
    if (!$to_etudiant) {
        error_log("❌ Aucun email trouvé pour: " . $etudiant['nom'] . " " . $etudiant['prenom']);
        return false;
    }
    
    $info_specialite = getInfoEtudiant($db, $etudiant['specialite_id'], $etudiant['annee_etude_id']);
    
    $table_jours = "<table border='1' cellpadding='8' style='border-collapse: collapse; width: 100%;'>
        <thead>
            <tr style='background-color: #f2f2f2;'>
                <th>Date</th>
                <th>Périodes</th>
                <th>Statut</th>
            </tr>
        </thead>
        <tbody>";
    
    foreach ($jours_details as $jour) {
        $table_jours .= "<tr>
            <td>" . date('d/m/Y', strtotime($jour['date_jour'])) . "</td>
            <td>" . htmlspecialchars($jour['periodes']) . "</td>
            <td><strong>" . htmlspecialchars($jour['statut_justification']) . "</strong></td>
        </tr>";
    }
    
    $table_jours .= "</tbody></table>";
    
    $numero_text = $numero_avertissement == 1 ? "1er" : $numero_avertissement . "ème";
    $cycle_text = $cycle_actuel > 0 ? " (Cycle $cycle_actuel)" : "";
    
    $subject = "Institut de Formation Paramédicale - $numero_text Avertissement$cycle_text";
    
    $message = "
    <html>
    <head>
        <style>
            body { font-family: Arial, sans-serif; line-height: 1.6; color: #333; }
            .container { max-width: 600px; margin: 0 auto; padding: 20px; }
            .header { background-color: #f39c12; color: white; padding: 20px; text-align: center; }
            .content { padding: 20px; background-color: #f9f9f9; }
            .footer { background-color: #333; color: white; padding: 10px; text-align: center; }
            .important { background-color: #fff3cd; border-left: 4px solid #ffc107; padding: 10px; margin: 15px 0; }
            .warning { background-color: #f8d7da; border-left: 4px solid #dc3545; padding: 10px; margin: 15px 0; }
        </style>
    </head>
    <body>
        <div class='container'>
            <div class='header'>
                <h2>Institut de Formation Paramédicale</h2>
                <h3>$numero_text AVERTISSEMENT$cycle_text</h3>
            </div>
            
            <div class='content'>
                <p>Cher(e) étudiant(e) <strong>" . htmlspecialchars($etudiant['prenom'] . ' ' . $etudiant['nom']) . "</strong>,</p>
                
                <p>Nous vous informons que vous avez reçu un <strong>$numero_text avertissement</strong> pour absence non justifiée.</p>
                
                <div class='warning'>
                    <h4>⚠️ Détail de vos jours d'absence :</h4>
                    $table_jours
                </div>
                
                <div class='important'>
                    <h4>📋 Informations importantes :</h4>
                    <ul>
                        <li><strong>Matricule :</strong> " . htmlspecialchars($etudiant['matricule']) . "</li>
                        <li><strong>Spécialité :</strong> " . htmlspecialchars($info_specialite['specialite'] . ' - ' . $info_specialite['annee']) . "</li>
                        <li><strong>Nombre de jours d'absence :</strong> " . count($jours_details) . " jour(s)</li>
                        <li><strong>Date de l'avertissement :</strong> " . date('d/m/Y') . "</li>
                    </ul>
                </div>
                
                <p><strong>Attention :</strong> Si vous atteignez 6 jours d'absence TOTALES (justifiées ou non), vous serez convoqué(e) chez le directeur de l'institut.</p>
                
                <p>Veuillez régulariser votre situation au plus vite.</p>
                
                <p>Cordialement,<br>
                La Direction de l'Institut de Formation Paramédicale</p>
            </div>
            
            <div class='footer'>
                <p>Institut de Formation Paramédicale<br>
                Email : " . htmlspecialchars($config['reply_to']) . "</p>
            </div>
        </div>
    </body>
    </html>";
    
    return envoyerEmailPHPMailer($to_etudiant, $subject, $message, $config);
}

// 14. Envoyer email convocation (adapté pour les jours)
function envoyerEmailConseil($db, $etudiant, $jours_details, $config, $numero_conseil, $cycle_actuel) {
    $to_etudiant = $etudiant['email'] ?? null;
    
    if (!$to_etudiant) {
        error_log("❌ Aucun email trouvé pour: " . $etudiant['nom'] . " " . $etudiant['prenom']);
        return false;
    }
    
    $info_specialite = getInfoEtudiant($db, $etudiant['specialite_id'], $etudiant['annee_etude_id']);
    
    $jours_justifies = 0;
    $jours_non_justifies = 0;
    
    foreach ($jours_details as $jour) {
        if ($jour['est_justifie'] == 1) {
            $jours_justifies++;
        } else {
            $jours_non_justifies++;
        }
    }
    
    $table_jours = "<table border='1' cellpadding='8' style='border-collapse: collapse; width: 100%;'>
        <thead>
            <tr style='background-color: #f2f2f2;'>
                <th>Date</th>
                <th>Périodes</th>
                <th>Statut</th>
            </tr>
        </thead>
        <tbody>";
    
    foreach ($jours_details as $jour) {
        $couleur_statut = $jour['est_justifie'] == 1 ? '#28a745' : '#dc3545';
        $table_jours .= "<tr>
            <td>" . date('d/m/Y', strtotime($jour['date_jour'])) . "</td>
            <td>" . htmlspecialchars($jour['periodes']) . "</td>
            <td style='color: $couleur_statut; font-weight: bold;'>" . htmlspecialchars($jour['statut_justification']) . "</td>
        </tr>";
    }
    
    $table_jours .= "</tbody></table>";
    
    $numero_text = $numero_conseil == 1 ? "1ère" : $numero_conseil . "ème";
    $cycle_text = $cycle_actuel > 0 ? " (Fin du Cycle $cycle_actuel)" : "";
    
    $subject = "Institut de Formation Paramédicale - $numero_text Convocation chez le Directeur";
    
    $message = "
    <html>
    <head>
        <style>
            body { font-family: Arial, sans-serif; line-height: 1.6; color: #333; }
            .container { max-width: 600px; margin: 0 auto; padding: 20px; }
            .header { background-color: #e74c3c; color: white; padding: 20px; text-align: center; }
            .content { padding: 20px; background-color: #f9f9f9; }
            .footer { background-color: #333; color: white; padding: 10px; text-align: center; }
            .urgent { background-color: #f8d7da; border: 2px solid #dc3545; padding: 15px; margin: 15px 0; }
            .info { background-color: #d1ecf1; border-left: 4px solid #17a2b8; padding: 10px; margin: 15px 0; }
            .summary { background-color: #fff3cd; padding: 10px; margin: 15px 0; }
        </style>
    </head>
    <body>
        <div class='container'>
            <div class='header'>
                <h2>Institut de Formation Paramédicale</h2>
                <h3>CONVOCATION CHEZ LE DIRECTEUR</h3>
                <h4>$numero_text CONVOCATION$cycle_text</h4>
            </div>
            
            <div class='content'>
                <div class='urgent'>
                    <h4>🚨 CONVOCATION URGENTE</h4>
                    <p>Cher(e) étudiant(e) <strong>" . htmlspecialchars($etudiant['prenom'] . ' ' . $etudiant['nom']) . "</strong>,</p>
                    <p>Vous êtes <strong>convoqué(e) chez le Directeur de l'Institut</strong> pour excès d'absences.</p>
                </div>
                
                <div class='summary'>
                    <h4>📊 RÉSUMÉ DE VOS JOURS D'ABSENCE :</h4>
                    <ul>
                        <li><strong>Total des jours d'absence :</strong> " . count($jours_details) . " jour(s)</li>
                        <li><strong>Jours justifiés :</strong> $jours_justifies</li>
                        <li><strong>Jours non justifiés :</strong> $jours_non_justifies</li>
                        <li><strong>Matricule :</strong> " . htmlspecialchars($etudiant['matricule']) . "</li>
                        <li><strong>Spécialité :</strong> " . htmlspecialchars($info_specialite['specialite'] . ' - ' . $info_specialite['annee']) . "</li>
                    </ul>
                </div>
                
                <h4>📅 Détail de vos jours d'absence :</h4>
                $table_jours
                
                <div class='info'>
                    <h4>ℹ️ IMPORTANT :</h4>
                    <p>Suite à cette convocation, <strong>un nouveau cycle commence</strong>.</p>
                    <p>Si vous accumulez à nouveau 4 jours d'absence non justifiées, vous recevrez un nouvel avertissement.</p>
                    <p>Si vous accumulez 6 jours d'absence totales, vous recevrez une nouvelle convocation.</p>
                </div>
                
                <p><strong>Veuillez vous présenter au bureau du directeur dès réception de cet email.</strong></p>
                
                <p>Cordialement,<br>
                La Direction de l'Institut de Formation Paramédicale</p>
            </div>
            
            <div class='footer'>
                <p>Institut de Formation Paramédicale<br>
                Email : " . htmlspecialchars($config['reply_to']) . "</p>
            </div>
        </div>
    </body>
    </html>";
    
    return envoyerEmailPHPMailer($to_etudiant, $subject, $message, $config);
}

// 15. Envoyer copie au directeur pour avertissement
function envoyerCopieDirecteurAvertissement($db, $etudiant, $jours_details, $config, $numero_avertissement, $cycle_actuel) {
    $info_specialite = getInfoEtudiant($db, $etudiant['specialite_id'], $etudiant['annee_etude_id']);
    
    $numero_text = $numero_avertissement == 1 ? "1er" : $numero_avertissement . "ème";
    $cycle_text = $cycle_actuel > 0 ? " (Cycle $cycle_actuel)" : "";
    
    $subject = "Copie - $numero_text Avertissement pour " . $etudiant['prenom'] . " " . $etudiant['nom'];
    
    $table_jours = "<table border='1' cellpadding='8' style='border-collapse: collapse;'>
        <thead>
            <tr style='background-color: #f2f2f2;'>
                <th>Date</th>
                <th>Périodes</th>
                <th>Statut</th>
            </tr>
        </thead>
        <tbody>";
    
    foreach ($jours_details as $jour) {
        $table_jours .= "<tr>
            <td>" . date('d/m/Y', strtotime($jour['date_jour'])) . "</td>
            <td>" . htmlspecialchars($jour['periodes']) . "</td>
            <td><strong>" . htmlspecialchars($jour['statut_justification']) . "</strong></td>
        </tr>";
    }
    
    $table_jours .= "</tbody></table>";
    
    $message = "
    <html>
    <head>
        <style>
            body { font-family: Arial, sans-serif; }
            .info { background-color: #e3f2fd; padding: 10px; margin: 10px 0; }
        </style>
    </head>
    <body>
        <h3>Copie d'avertissement envoyé à un étudiant</h3>
        
        <div class='info'>
            <h4>Informations de l'étudiant :</h4>
            <p><strong>Nom complet :</strong> " . htmlspecialchars($etudiant['prenom'] . ' ' . $etudiant['nom']) . "</p>
            <p><strong>Matricule :</strong> " . htmlspecialchars($etudiant['matricule']) . "</p>
            <p><strong>Spécialité :</strong> " . htmlspecialchars($info_specialite['specialite'] . ' - ' . $info_specialite['annee']) . "</p>
            <p><strong>Email :</strong> " . htmlspecialchars($etudiant['email'] ?? 'Non renseigné') . "</p>
            <p><strong>$numero_text avertissement$cycle_text</strong></p>
        </div>
        
        <h4>Détail des jours d'absence :</h4>
        $table_jours
        
        <p><em>Cet email est envoyé automatiquement pour information.</em></p>
    </body>
    </html>";
    
    return envoyerEmailPHPMailer($config['directeur_email'], $subject, $message, $config);
}

// 16. Envoyer copie au directeur pour convocation
function envoyerCopieDirecteurConseil($db, $etudiant, $jours_details, $config, $numero_conseil, $cycle_actuel) {
    $info_specialite = getInfoEtudiant($db, $etudiant['specialite_id'], $etudiant['annee_etude_id']);
    
    $jours_justifies = 0;
    $jours_non_justifies = 0;
    
    foreach ($jours_details as $jour) {
        if ($jour['est_justifie'] == 1) {
            $jours_justifies++;
        } else {
            $jours_non_justifies++;
        }
    }
    
    $numero_text = $numero_conseil == 1 ? "1ère" : $numero_conseil . "ème";
    $cycle_text = $cycle_actuel > 0 ? " (Fin du Cycle $cycle_actuel)" : "";
    
    $subject = "URGENT - Convocation pour " . $etudiant['prenom'] . " " . $etudiant['nom'];
    
    $message = "
    <html>
    <head>
        <style>
            body { font-family: Arial, sans-serif; }
            .urgent { background-color: #f8d7da; padding: 15px; border-left: 4px solid #dc3545; margin: 10px 0; }
            .info { background-color: #e3f2fd; padding: 10px; margin: 10px 0; }
        </style>
    </head>
    <body>
        <div class='urgent'>
            <h3>🚨 CONVOCATION URGENTE - $numero_text convocation$cycle_text</h3>
        </div>
        
        <div class='info'>
            <h4>Étudiant concerné :</h4>
            <p><strong>Nom complet :</strong> " . htmlspecialchars($etudiant['prenom'] . ' ' . $etudiant['nom']) . "</p>
            <p><strong>Matricule :</strong> " . htmlspecialchars($etudiant['matricule']) . "</p>
            <p><strong>Spécialité :</strong> " . htmlspecialchars($info_specialite['specialite'] . ' - ' . $info_specialite['annee']) . "</p>
            <p><strong>Email :</strong> " . htmlspecialchars($etudiant['email'] ?? 'Non renseigné') . "</p>
        </div>
        
        <h4>Résumé des jours d'absence :</h4>
        <ul>
            <li><strong>Total des jours d'absence :</strong> " . count($jours_details) . " jour(s)</li>
            <li><strong>Jours justifiés :</strong> $jours_justifies</li>
            <li><strong>Jours non justifiés :</strong> $jours_non_justifies</li>
        </ul>
        
        <p><strong>Action :</strong> L'étudiant a été convoqué chez vous par email.</p>
        <p><strong>Note :</strong> Suite à cette convocation, un nouveau cycle commence pour cet étudiant.</p>
        
        <p><em>Cet email est envoyé automatiquement pour information.</em></p>
    </body>
    </html>";
    
    return envoyerEmailPHPMailer($config['directeur_email'], $subject, $message, $config);
}

// 17. Récupérer l'historique
function getHistoriqueAvertissements($db, $recherche_nom = '') {
    try {
        $query = "
            SELECT ae.*, e.nom, e.prenom, e.matricule, e.email, 
                   s.nom as specialite_nom, ae.nb_absences, ae.numero_avertissement, ae.cycle
            FROM avertissements_envoyes ae
            JOIN etudiants e ON ae.etudiant_id = e.id
            LEFT JOIN specialites s ON e.specialite_id = s.id
            WHERE 1=1
        ";
        
        $params = [];
        
        if (!empty($recherche_nom)) {
            $query .= " AND (e.nom LIKE ? OR e.prenom LIKE ? OR e.matricule LIKE ?)";
            $search_term = "%$recherche_nom%";
            $params = [$search_term, $search_term, $search_term];
        }
        
        $query .= " ORDER BY ae.date_envoi DESC, ae.cycle DESC";
        
        $stmt = $db->prepare($query);
        $stmt->execute($params);
        $result = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        return $result;
    } catch (PDOException $e) {
        error_log("❌ Erreur getHistoriqueAvertissements: " . $e->getMessage());
        return [];
    }
}

// 18. Récupérer les informations de spécialité
function getInfoEtudiant($db, $specialite_id, $annee_etude_id) {
    try {
        $query = "SELECT s.nom as specialite, ae.nom as annee 
                  FROM specialites s, annees_etude ae 
                  WHERE s.id = ? AND ae.id = ?";
        $stmt = $db->prepare($query);
        $stmt->execute([$specialite_id, $annee_etude_id]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$result) {
            $query_s = "SELECT nom as specialite FROM specialites WHERE id = ?";
            $stmt_s = $db->prepare($query_s);
            $stmt_s->execute([$specialite_id]);
            $specialite = $stmt_s->fetch(PDO::FETCH_ASSOC);
            
            $query_a = "SELECT nom as annee FROM annees_etude WHERE id = ?";
            $stmt_a = $db->prepare($query_a);
            $stmt_a->execute([$annee_etude_id]);
            $annee = $stmt_a->fetch(PDO::FETCH_ASSOC);
            
            return [
                'specialite' => $specialite['specialite'] ?? 'Inconnue',
                'annee' => $annee['annee'] ?? 'Inconnue'
            ];
        }
        
        return $result;
    } catch (PDOException $e) {
        error_log("Erreur getInfoEtudiant: " . $e->getMessage());
        return ['specialite' => 'Inconnue', 'annee' => 'Inconnue'];
    }
}

// Récupérer les données
$etudiants_avertissement = getEtudiantsAvertissement($db);
$etudiants_conseil = getEtudiantsConseil($db);

// Récupérer l'historique
$recherche_nom = $_GET['recherche'] ?? '';
$historique_avertissements = getHistoriqueAvertissements($db, $recherche_nom);

// Traitement AJAX pour les envois d'emails
if (isset($_POST['action'])) {
    if (ob_get_length()) {
        ob_clean();
    }
    
    if ($_POST['action'] == 'envoyer_avertissement') {
        $etudiant_id = $_POST['etudiant_id'];
        
        error_log("🚀 DÉBUT TRAITEMENT AVERTISSEMENT POUR ÉTUDIANT: $etudiant_id");
        
        $query = "SELECT * FROM etudiants WHERE id = ?";
        $stmt = $db->prepare($query);
        $stmt->execute([$etudiant_id]);
        $etudiant = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$etudiant) {
            error_log("❌ Étudiant non trouvé: $etudiant_id");
            echo json_encode(['success' => false, 'message' => 'Étudiant non trouvé']);
            exit();
        }
        
        $cycle_actuel = getCycleActuel($db, $etudiant_id);
        
        $query_num = "SELECT COUNT(*) as nb_avertissements 
                      FROM avertissements_envoyes 
                      WHERE etudiant_id = ? AND cycle = ? AND type = 'avertissement'";
        $stmt_num = $db->prepare($query_num);
        $stmt_num->execute([$etudiant_id, $cycle_actuel]);
        $num_result = $stmt_num->fetch(PDO::FETCH_ASSOC);
        $numero_avertissement = $num_result['nb_avertissements'] + 1;
        
        $jours_details = getJoursAbsenceDetailAvertissement($db, $etudiant_id);
        $nb_jours = count($jours_details);
        
        if ($nb_jours < 4) {
            error_log("❌ Pas assez de jours d'absence: $nb_jours");
            echo json_encode(['success' => false, 'message' => 'Un avertissement doit contenir 4 jours d\'absence NON JUSTIFIÉES']);
            exit();
        }
        
        $enregistrement_reussi = enregistrerAvertissement($db, $etudiant_id, $nb_jours, $numero_avertissement, $cycle_actuel);
        
        if (!$enregistrement_reussi) {
            error_log("❌ Échec enregistrement avertissement");
            echo json_encode(['success' => false, 'message' => 'Erreur: impossible d\'enregistrer l\'avertissement']);
            exit();
        }
        
        $result_email_etudiant = envoyerEmailAvertissement($db, $etudiant, $jours_details, $config_email_institut, $numero_avertissement, $cycle_actuel);
        $result_email_directeur = envoyerCopieDirecteurAvertissement($db, $etudiant, $jours_details, $config_email_institut, $numero_avertissement, $cycle_actuel);
        
        if ($result_email_etudiant) {
            error_log("✅ Email envoyé avec succès à l'étudiant");
        } else {
            error_log("❌ Échec envoi email à l'étudiant");
        }
        
        $message_copie = $result_email_directeur ? " + Copie au directeur" : " (Copie directeur échouée)";
        
        header('Content-Type: application/json');
        echo json_encode([
            'success' => $result_email_etudiant, 
            'message' => $result_email_etudiant ? 
                "✅ " . ($numero_avertissement == 1 ? "1er" : $numero_avertissement . "ème") . " avertissement envoyé - " . $nb_jours . " jours d'absence NON JUSTIFIÉES" . $message_copie : 
                "❌ Erreur lors de l'envoi",
            'etudiant_id' => $etudiant_id
        ]);
        exit();
    }
    elseif ($_POST['action'] == 'envoyer_conseil') {
        $etudiant_id = $_POST['etudiant_id'];
        
        error_log("🚀 DÉBUT TRAITEMENT CONVOCATION POUR ÉTUDIANT: $etudiant_id");
        
        $query = "SELECT * FROM etudiants WHERE id = ?";
        $stmt = $db->prepare($query);
        $stmt->execute([$etudiant_id]);
        $etudiant = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$etudiant) {
            error_log("❌ Étudiant non trouvé: $etudiant_id");
            echo json_encode(['success' => false, 'message' => 'Étudiant non trouvé']);
            exit();
        }
        
        $cycle_actuel = getCycleActuel($db, $etudiant_id);
        
        $query_num = "SELECT COUNT(*) as nb_conseils_total 
                      FROM avertissements_envoyes 
                      WHERE etudiant_id = ? AND type = 'conseil'";
        $stmt_num = $db->prepare($query_num);
        $stmt_num->execute([$etudiant_id]);
        $num_result = $stmt_num->fetch(PDO::FETCH_ASSOC);
        $numero_conseil = $num_result['nb_conseils_total'] + 1;
        
        $jours_details = getJoursAbsenceDetailConseil($db, $etudiant_id);
        $total_jours = count($jours_details);
        
        if ($total_jours < 6) {
            error_log("❌ Pas assez de jours d'absence: $total_jours");
            echo json_encode(['success' => false, 'message' => 'Une convocation doit contenir 6 jours d\'absence TOTALES']);
            exit();
        }
        
        $enregistrement_reussi = enregistrerConseil($db, $etudiant_id, $total_jours, $numero_conseil, $cycle_actuel);
        
        if (!$enregistrement_reussi) {
            error_log("❌ Échec enregistrement convocation");
            echo json_encode(['success' => false, 'message' => 'Erreur: impossible d\'enregistrer la convocation']);
            exit();
        }
        
        $result_email_etudiant = envoyerEmailConseil($db, $etudiant, $jours_details, $config_email_institut, $numero_conseil, $cycle_actuel);
        $result_email_directeur = envoyerCopieDirecteurConseil($db, $etudiant, $jours_details, $config_email_institut, $numero_conseil, $cycle_actuel);
        
        if ($result_email_etudiant) {
            error_log("✅ Email envoyé avec succès à l'étudiant");
        } else {
            error_log("❌ Échec envoi email à l'étudiant");
        }
        
        $message_copie = $result_email_directeur ? " + Copie au directeur" : " (Copie directeur échouée)";
        
        header('Content-Type: application/json');
        echo json_encode([
            'success' => $result_email_etudiant, 
            'message' => $result_email_etudiant ? 
                "✅ " . ($numero_conseil == 1 ? "1ère" : $numero_conseil . "ème") . " convocation envoyée - " . $total_jours . " jours d'absence TOTALES" . $message_copie : 
                "❌ Erreur lors de l'envoi",
            'etudiant_id' => $etudiant_id
        ]);
        exit();
    }
}
?>

<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Système d'Avertissements et Convocation - IFS Constantine</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        :root {
            --warning-color: #f39c12;
            --danger-color: #e74c3c;
            --info-color: #3498db;
            --success-color: #27ae60;
        }
        
        body {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        }
        
        .container {
            background: rgba(255, 255, 255, 0.95);
            border-radius: 15px;
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.2);
            margin-top: 20px;
            margin-bottom: 20px;
            padding: 30px;
        }
        
        .card {
            border: none;
            border-radius: 12px;
            box-shadow: 0 4px 15px rgba(0, 0, 0, 0.1);
            margin-bottom: 25px;
        }
        
        .student-row {
            border-left: 4px solid;
            transition: all 0.3s ease;
        }
        
        .student-row:hover {
            transform: translateX(5px);
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.1);
        }
        
        .avertissement-row { border-left-color: var(--warning-color); }
        .conseil-row { border-left-color: var(--danger-color); }
        .historique-row { border-left-color: var(--info-color); }
        
        .btn-envoyer {
            background: linear-gradient(135deg, var(--success-color), #2ecc71);
            border: none;
            border-radius: 8px;
            padding: 8px 20px;
            font-weight: 600;
            color: white;
            transition: all 0.3s ease;
            margin-right: 5px;
        }
        
        .btn-envoyer:hover {
            background: linear-gradient(135deg, #229954, var(--success-color));
            transform: translateY(-2px);
            box-shadow: 0 4px 8px rgba(0, 0, 0, 0.2);
        }
        
        .badge-absence {
            font-size: 0.8em;
            padding: 6px 10px;
            margin: 2px;
        }
        
        .badge-justifie { background-color: #28a745; color: white; }
        .badge-non-justifie { background-color: #dc3545; color: white; }
        .badge-avertissement { background-color: var(--warning-color); color: white; }
        .badge-conseil { background-color: var(--danger-color); color: white; }
        
        #message-container {
            position: fixed;
            top: 20px;
            right: 20px;
            z-index: 1000;
            min-width: 300px;
        }
        
        .nav-tabs .nav-link {
            border: none;
            color: #495057;
            font-weight: 500;
            padding: 12px 25px;
            margin: 0 5px;
        }
        
        .nav-tabs .nav-link.active {
            background: var(--info-color);
            color: white;
            border-radius: 8px;
        }
        
        .tab-content {
            margin-top: 20px;
        }
        
        .count-badge {
            font-size: 0.7em;
            margin-left: 5px;
            vertical-align: middle;
        }
        
        .cycle-badge {
            background: linear-gradient(135deg, #9b59b6, #8e44ad);
            color: white;
            padding: 4px 8px;
            border-radius: 4px;
            font-size: 0.7em;
            margin-left: 5px;
        }
        
        .grave-badge {
            background: linear-gradient(135deg, #e74c3c, #c0392b);
            color: white;
            padding: 4px 8px;
            border-radius: 4px;
            font-size: 0.7em;
            margin-left: 5px;
        }
        
        .rules-box {
            background: linear-gradient(135deg, #f39c12, #e67e22);
            color: white;
            border-radius: 10px;
            padding: 20px;
            margin-bottom: 20px;
        }
        
        .rule-item {
            display: flex;
            align-items: center;
            margin-bottom: 10px;
            padding: 10px;
            background: rgba(255, 255, 255, 0.1);
            border-radius: 5px;
        }
        
        .rule-icon {
            font-size: 1.5em;
            margin-right: 15px;
            width: 30px;
            text-align: center;
        }
        
        .btn-disabled {
            background: #6c757d;
            border: none;
            border-radius: 8px;
            padding: 8px 20px;
            font-weight: 600;
            color: white;
            margin-right: 5px;
            cursor: not-allowed;
            opacity: 0.6;
        }
        
        /* Barre de navigation complète */
        .nav-bar {
            background: linear-gradient(135deg, #2c3e50, #34495e);
            border-radius: 10px;
            padding: 15px;
            margin-bottom: 20px;
        }
        
        .nav-title {
            color: white;
            text-align: center;
            margin-bottom: 15px;
        }
        
        .nav-buttons {
            display: flex;
            flex-wrap: wrap;
            gap: 5px;
            justify-content: center;
        }
        
        .nav-btn {
            border-radius: 8px;
            padding: 8px 15px;
            font-weight: 500;
            font-size: 0.9rem;
            transition: all 0.3s ease;
            border: 1px solid transparent;
        }
        
        .nav-btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 8px rgba(0, 0, 0, 0.2);
        }
        
        .nav-btn-outline-light {
            border-color: rgba(255, 255, 255, 0.5);
            color: white;
        }
        
        .nav-btn-outline-light:hover {
            background-color: rgba(255, 255, 255, 0.1);
            border-color: white;
        }
        
        .nav-btn-light {
            background-color: white;
            color: #2c3e50;
            border-color: white;
        }
        
        .nav-btn-light:hover {
            background-color: #f8f9fa;
            color: #2c3e50;
        }
        
        .nav-btn-outline-warning {
            border-color: #ffc107;
            color: #ffc107;
        }
        
        .nav-btn-outline-warning:hover {
            background-color: rgba(255, 193, 7, 0.1);
            border-color: #ffc107;
        }
        
        .nav-btn-outline-danger {
            border-color: #dc3545;
            color: #dc3545;
        }
        
        .nav-btn-outline-danger:hover {
            background-color: rgba(220, 53, 69, 0.1);
            border-color: #dc3545;
        }
        
        .nav-btn-outline-info {
            border-color: #17a2b8;
            color: #17a2b8;
        }
        
        .nav-btn-outline-info:hover {
            background-color: rgba(23, 162, 184, 0.1);
            border-color: #17a2b8;
        }
        
        .nav-btn-outline-success {
            border-color: #28a745;
            color: #28a745;
        }
        
        .nav-btn-outline-success:hover {
            background-color: rgba(40, 167, 69, 0.1);
            border-color: #28a745;
        }
        
        .nav-btn-outline-primary {
            border-color: #007bff;
            color: #007bff;
        }
        
        .nav-btn-outline-primary:hover {
            background-color: rgba(0, 123, 255, 0.1);
            border-color: #007bff;
        }
        
        .logic-box {
            background: linear-gradient(135deg, #3498db, #2980b9);
            color: white;
            border-radius: 10px;
            padding: 15px;
            margin-bottom: 20px;
        }
    </style>
</head>
<body>
    <div class="container mt-4">
        <div class="row">
            <div class="col-12">
                <!-- Container pour les messages -->
                <div id="message-container"></div>

                <!-- Barre de navigation COMPLÈTE -->
                <div class="nav-bar">
                    <h4 class="nav-title">
                        <i class="fas fa-university me-2"></i>
                        Institut de Formation Supérieure - Constantine
                    </h4>
                    
                    <div class="nav-buttons">
                        <!-- Gestion des absences -->
                        <a href="gerer_absences.php" class="btn nav-btn-outline-light">
                            <i class="fas fa-calendar-alt me-2"></i>Gérer les Absences
                        </a>
                        
                        <!-- Suivi et statistiques -->
                        <a href="suivi_absences.php" class="btn nav-btn-outline-info">
                            <i class="fas fa-chart-line me-2"></i>Suivi des Absences
                        </a>
                        
                        <!-- Absences à justifier -->
                        <a href="absences_a_justifier.php" class="btn nav-btn-outline-warning">
                            <i class="fas fa-clock me-2"></i>Absences à Justifier
                        </a>
                        
                        <!-- Consulter justifications -->
                        <a href="consulter_justifications.php" class="btn nav-btn-outline-success">
                            <i class="fas fa-file-alt me-2"></i>Consulter Justifications
                        </a>
                        
                        <!-- Absences récurrentes -->
                        <a href="absences_recurrentes.php" class="btn nav-btn-outline-danger">
                            <i class="fas fa-redo me-2"></i>Absences Récurrentes
                        </a>
                        
                        <!-- Statistiques -->
                        <a href="statistiques.php" class="btn nav-btn-outline-primary">
                            <i class="fas fa-chart-pie me-2"></i>Statistiques
                        </a>
                        
                        <!-- Mise en demeure -->
                        <a href="mise_en_demeure.php" class="btn nav-btn-outline-warning">
                            <i class="fas fa-exclamation-circle me-2"></i>Mise en Demeure
                        </a>
                        
                        <!-- Radiation -->
                        <a href="radiation.php" class="btn nav-btn-outline-danger">
                            <i class="fas fa-user-times me-2"></i>Radiation
                        </a>
                        
                        <!-- Avertissements & Convocation (actif) -->
                        <a href="conseil_discipline.php" class="btn nav-btn-light">
                            <i class="fas fa-gavel me-2"></i>Avertissements & Convocation
                        </a>
                    </div>
                </div>

                <!-- Nouvelle logique -->
                <div class="logic-box">
                    <h5 class="mb-3"><i class="fas fa-calculator me-2"></i>NOUVELLE LOGIQUE DE CALCUL</h5>
                    <div class="row">
                        <div class="col-md-4 text-center mb-3">
                            <div class="bg-white text-dark p-3 rounded">
                                <i class="fas fa-sun fa-2x text-warning mb-2"></i>
                                <h6 class="mb-1">Absence le matin</h6>
                                <h4 class="text-danger">= 1 jour d'absence</h4>
                            </div>
                        </div>
                        <div class="col-md-4 text-center mb-3">
                            <div class="bg-white text-dark p-3 rounded">
                                <i class="fas fa-moon fa-2x text-info mb-2"></i>
                                <h6 class="mb-1">Absence l'après-midi</h6>
                                <h4 class="text-danger">= 1 jour d'absence</h4>
                            </div>
                        </div>
                        <div class="col-md-4 text-center mb-3">
                            <div class="bg-white text-dark p-3 rounded">
                                <i class="fas fa-calendar-day fa-2x text-success mb-2"></i>
                                <h6 class="mb-1">Absence matin + après-midi</h6>
                                <h4 class="text-danger">= 1 jour d'absence</h4>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Règles du système -->
                <div class="rules-box">
                    <h4 class="mb-3"><i class="fas fa-gavel me-2"></i>Règles du Système - BASÉ SUR LES JOURS</h4>
                    <div class="rule-item">
                        <div class="rule-icon">📧</div>
                        <div>
                            <strong>Avertissement</strong><br>
                            <small>4 JOURS d'absence NON JUSTIFIÉES → Apparaît automatiquement</small>
                        </div>
                    </div>
                    <div class="rule-item">
                        <div class="rule-icon">⚖️</div>
                        <div>
                            <strong>Convocation</strong><br>
                            <small>6 JOURS d'absence TOTALES → Apparaît automatiquement</small>
                        </div>
                    </div>
                    <div class="rule-item">
                        <div class="rule-icon">🚫</div>
                        <div>
                            <strong>Exclusivité</strong><br>
                            <small>Une convocation ne peut pas apparaître en même temps qu'un avertissement</small>
                        </div>
                    </div>
                    <div class="alert alert-warning mb-0 mt-3">
                        <i class="fas fa-exclamation-triangle me-2"></i>
                        <strong>Note :</strong> Une convocation peut être envoyée directement sans avertissement si l'étudiant atteint 6 JOURS d'absence justifiées.
                    </div>
                </div>

                <!-- Navigation par onglets -->
                <ul class="nav nav-tabs" id="mainTabs" role="tablist">
                    <li class="nav-item" role="presentation">
                        <button class="nav-link active" id="avertissements-tab" data-bs-toggle="tab" data-bs-target="#avertissements" type="button" role="tab">
                            <i class="fas fa-exclamation-triangle me-2"></i>Avertissements
                            <span class="badge bg-warning count-badge"><?php echo count($etudiants_avertissement); ?></span>
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="conseil-tab" data-bs-toggle="tab" data-bs-target="#conseil" type="button" role="tab">
                            <i class="fas fa-gavel me-2"></i>Convocation
                            <span class="badge bg-danger count-badge"><?php echo count($etudiants_conseil); ?></span>
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="consultation-tab" data-bs-toggle="tab" data-bs-target="#consultation" type="button" role="tab">
                            <i class="fas fa-history me-2"></i>Historique
                            <span class="badge bg-info count-badge"><?php echo count($historique_avertissements); ?></span>
                        </button>
                    </li>
                </ul>

                <div class="tab-content" id="mainTabContent">
                    <!-- Onglet Avertissements -->
                    <div class="tab-pane fade show active" id="avertissements" role="tabpanel">
                        <div class="card">
                            <div class="card-header bg-warning text-dark">
                                <h5 class="mb-0">
                                    <i class="fas fa-exclamation-triangle me-2"></i>
                                    Avertissements - 4 JOURS d'absence NON JUSTIFIÉES
                                    <span class="badge bg-danger float-end fs-6">
                                        <?php echo count($etudiants_avertissement); ?> étudiant(s)
                                    </span>
                                </h5>
                            </div>
                            <div class="card-body">
                                <?php if (!empty($etudiants_avertissement)): ?>
                                <div class="table-responsive">
                                    <table class="table table-hover">
                                        <thead class="table-light">
                                            <tr>
                                                <th>#</th>
                                                <th>Étudiant</th>
                                                <th>Spécialité</th>
                                                <th>Jours d'absence</th>
                                                <th>Cycle</th>
                                                <th class="text-center">Action</th>
                                            </tr>
                                        </thead>
                                        <tbody id="avertissementTable">
                                            <?php foreach($etudiants_avertissement as $index => $etudiant): 
                                                $info_etudiant = getInfoEtudiant($db, $etudiant['specialite_id'], $etudiant['annee_etude_id']);
                                                $cycle_actuel = $etudiant['cycle_actuel'];
                                                $numero_avertissement = $etudiant['numero_avertissement'];
                                            ?>
                                            <tr class="student-row avertissement-row" id="avertissement-<?php echo $etudiant['id']; ?>">
                                                <td class="fw-bold"><?php echo $index + 1; ?></td>
                                                <td>
                                                    <strong><?php echo htmlspecialchars($etudiant['nom'] . ' ' . $etudiant['prenom']); ?></strong>
                                                    <br><small class="text-muted"><?php echo htmlspecialchars($etudiant['matricule']); ?></small>
                                                    <br><small class="text-muted"><?php echo htmlspecialchars($etudiant['email'] ?? 'Email non renseigné'); ?></small>
                                                </td>
                                                <td><?php echo htmlspecialchars($info_etudiant['specialite'] . ' - ' . $info_etudiant['annee']); ?></td>
                                                <td>
                                                    <span class="badge badge-absence badge-non-justifie">
                                                        <?php echo $etudiant['nb_jours_absence']; ?> jours
                                                    </span>
                                                    <br><small class="text-muted">Non justifiés</small>
                                                </td>
                                                <td>
                                                    <?php if ($cycle_actuel > 0): ?>
                                                        <span class="cycle-badge">
                                                            Cycle <?php echo $cycle_actuel; ?>
                                                        </span>
                                                        <?php if ($cycle_actuel >= 2): ?>
                                                            <br><span class="grave-badge">GRAVE</span>
                                                        <?php endif; ?>
                                                    <?php else: ?>
                                                        <span class="text-muted">Premier</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="text-center">
                                                    <?php if (!empty($etudiant['email'])): ?>
                                                    <button type="button" class="btn btn-envoyer" onclick="envoyerAvertissement(<?php echo $etudiant['id']; ?>, '<?php echo addslashes($etudiant['nom'] . ' ' . $etudiant['prenom']); ?>', <?php echo $numero_avertissement; ?>, <?php echo $cycle_actuel; ?>)">
                                                        <i class="fas fa-envelope me-1"></i>
                                                        <?php echo $numero_avertissement == 1 ? '1er Avertissement' : $numero_avertissement . 'ème Avertissement'; ?>
                                                    </button>
                                                    <?php else: ?>
                                                    <button type="button" class="btn btn-disabled" disabled title="Email non disponible">
                                                        <i class="fas fa-envelope me-1"></i>
                                                        Envoyer
                                                    </button>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                                <?php else: ?>
                                <div class="text-center py-5">
                                    <i class="fas fa-check-circle fa-3x text-success mb-3"></i>
                                    <h5 class="text-success">Aucun étudiant en avertissement</h5>
                                    <p class="text-muted">Aucun étudiant n'a atteint 4 JOURS d'absence NON JUSTIFIÉES.</p>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <!-- Onglet Convocation -->
                    <div class="tab-pane fade" id="conseil" role="tabpanel">
                        <div class="card">
                            <div class="card-header bg-danger text-white">
                                <h5 class="mb-0">
                                    <i class="fas fa-gavel me-2"></i>
                                    Convocation - 6 JOURS d'absence TOTALES
                                    <span class="badge bg-dark float-end fs-6">
                                        <?php echo count($etudiants_conseil); ?> étudiant(s)
                                    </span>
                                </h5>
                            </div>
                            <div class="card-body">
                                <?php if (!empty($etudiants_conseil)): ?>
                                <div class="table-responsive">
                                    <table class="table table-hover">
                                        <thead class="table-light">
                                            <tr>
                                                <th>#</th>
                                                <th>Étudiant</th>
                                                <th>Spécialité</th>
                                                <th>Jours d'absence</th>
                                                <th>Cycle</th>
                                                <th class="text-center">Action</th>
                                            </tr>
                                        </thead>
                                        <tbody id="conseilTable">
                                            <?php foreach($etudiants_conseil as $index => $etudiant): 
                                                $info_etudiant = getInfoEtudiant($db, $etudiant['specialite_id'], $etudiant['annee_etude_id']);
                                                $cycle_actuel = $etudiant['cycle_actuel'];
                                                $numero_conseil = $etudiant['numero_conseil'];
                                            ?>
                                            <tr class="student-row conseil-row" id="conseil-<?php echo $etudiant['id']; ?>">
                                                <td class="fw-bold"><?php echo $index + 1; ?></td>
                                                <td>
                                                    <strong><?php echo htmlspecialchars($etudiant['nom'] . ' ' . $etudiant['prenom']); ?></strong>
                                                    <br><small class="text-muted"><?php echo htmlspecialchars($etudiant['matricule']); ?></small>
                                                    <br><small class="text-muted"><?php echo htmlspecialchars($etudiant['email'] ?? 'Email non renseigné'); ?></small>
                                                </td>
                                                <td><?php echo htmlspecialchars($info_etudiant['specialite'] . ' - ' . $info_etudiant['annee']); ?></td>
                                                <td>
                                                    <span class="badge badge-absence bg-dark">
                                                        Total: <?php echo $etudiant['nb_jours_total']; ?>
                                                    </span>
                                                    <span class="badge badge-absence badge-non-justifie">
                                                        Non justifiés: <?php echo $etudiant['nb_jours_non_justifies']; ?>
                                                    </span>
                                                    <?php if ($etudiant['nb_jours_justifies'] > 0): ?>
                                                    <span class="badge badge-absence badge-justifie">
                                                        Justifiés: <?php echo $etudiant['nb_jours_justifies']; ?>
                                                    </span>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <span class="cycle-badge">
                                                        Cycle <?php echo $cycle_actuel; ?>
                                                    </span>
                                                    <?php if ($cycle_actuel >= 2): ?>
                                                        <br><span class="grave-badge">TRÈS GRAVE</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="text-center">
                                                    <?php if (!empty($etudiant['email'])): ?>
                                                    <button type="button" class="btn btn-envoyer" onclick="envoyerConseil(<?php echo $etudiant['id']; ?>, '<?php echo addslashes($etudiant['nom'] . ' ' . $etudiant['prenom']); ?>', <?php echo $numero_conseil; ?>, <?php echo $cycle_actuel; ?>)">
                                                        <i class="fas fa-gavel me-1"></i>
                                                        <?php echo $numero_conseil == 1 ? '1ère Convocation' : $numero_conseil . 'ème Convocation'; ?>
                                                    </button>
                                                    <?php else: ?>
                                                    <button type="button" class="btn btn-disabled" disabled title="Email non disponible">
                                                        <i class="fas fa-gavel me-1"></i>
                                                        Envoyer
                                                    </button>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                                <?php else: ?>
                                <div class="text-center py-5">
                                    <i class="fas fa-check-circle fa-3x text-success mb-3"></i>
                                    <h5 class="text-success">Aucun étudiant pour convocation</h5>
                                    <p class="text-muted">Aucun étudiant n'a atteint 6 JOURS d'absence TOTALES.</p>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <!-- Onglet Historique -->
                    <div class="tab-pane fade" id="consultation" role="tabpanel">
                        <!-- Barre de recherche -->
                        <div class="card mb-4">
                            <div class="card-header bg-info text-white">
                                <h5 class="mb-0"><i class="fas fa-search me-2"></i>Recherche</h5>
                            </div>
                            <div class="card-body">
                                <form method="GET" class="row g-3">
                                    <div class="col-md-8">
                                        <input type="text" class="form-control" name="recherche" 
                                               value="<?php echo htmlspecialchars($recherche_nom); ?>" 
                                               placeholder="Nom, prénom ou matricule...">
                                    </div>
                                    <div class="col-md-2">
                                        <button type="submit" class="btn btn-info w-100">
                                            <i class="fas fa-search me-2"></i>Rechercher
                                        </button>
                                    </div>
                                    <div class="col-md-2">
                                        <a href="conseil_discipline.php" class="btn btn-outline-secondary w-100">
                                            <i class="fas fa-times me-2"></i>Effacer
                                        </a>
                                    </div>
                                </form>
                            </div>
                        </div>

                        <!-- Section Historique -->
                        <div class="card">
                            <div class="card-header bg-info text-white">
                                <h5 class="mb-0">
                                    <i class="fas fa-history me-2"></i>
                                    Historique
                                    <span class="badge bg-light text-dark float-end fs-6">
                                        <?php echo count($historique_avertissements); ?> enregistrement(s)
                                    </span>
                                </h5>
                            </div>
                            <div class="card-body">
                                <?php if (!empty($historique_avertissements)): ?>
                                <div class="table-responsive">
                                    <table class="table table-hover">
                                        <thead class="table-light">
                                            <tr>
                                                <th>#</th>
                                                <th>Étudiant</th>
                                                <th>Type</th>
                                                <th>Numéro</th>
                                                <th>Cycle</th>
                                                <th>Date</th>
                                                <th>Jours d'absence</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach($historique_avertissements as $index => $historique): 
                                                $type_class = $historique['type'] == 'avertissement' ? 'badge-avertissement' : 'badge-conseil';
                                                $type_text = $historique['type'] == 'avertissement' ? 'Avertissement' : 'Convocation';
                                                $numero_text = $historique['type'] == 'avertissement' ? 
                                                    ($historique['numero_avertissement'] == 1 ? '1er' : $historique['numero_avertissement'] . 'ème') : 
                                                    ($historique['numero_avertissement'] == 1 ? '1ère' : $historique['numero_avertissement'] . 'ème');
                                            ?>
                                            <tr class="student-row historique-row">
                                                <td class="fw-bold"><?php echo $index + 1; ?></td>
                                                <td>
                                                    <strong><?php echo htmlspecialchars($historique['prenom'] . ' ' . $historique['nom']); ?></strong>
                                                    <br><small class="text-muted"><?php echo htmlspecialchars($historique['matricule']); ?></small>
                                                    <?php if (!empty($historique['specialite_nom'])): ?>
                                                    <br><small class="text-muted"><?php echo htmlspecialchars($historique['specialite_nom']); ?></small>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <span class="badge <?php echo $type_class; ?>">
                                                        <?php echo $type_text; ?>
                                                    </span>
                                                </td>
                                                <td><?php echo $numero_text; ?></td>
                                                <td>
                                                    <span class="cycle-badge">
                                                        Cycle <?php echo $historique['cycle']; ?>
                                                    </span>
                                                </td>
                                                <td><?php echo date('d/m/Y H:i', strtotime($historique['date_envoi'])); ?></td>
                                                <td>
                                                    <span class="badge badge-absence bg-dark">
                                                        <?php echo $historique['nb_absences']; ?> jours
                                                    </span>
                                                </td>
                                            </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                                <?php else: ?>
                                <div class="text-center py-5">
                                    <i class="fas fa-history fa-3x text-info mb-3"></i>
                                    <h5 class="text-info">Aucun historique</h5>
                                    <p class="text-muted">Aucun avertissement ou convocation n'a été envoyé.</p>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        function envoyerAvertissement(etudiantId, nomEtudiant, numeroAvertissement, cycleActuel) {
            let messageConfirmation = `Voulez-vous envoyer le ${numeroAvertissement == 1 ? "1er" : numeroAvertissement + "ème"} avertissement à ${nomEtudiant} ?\n\n- 4 JOURS d'absence NON JUSTIFIÉES\n- Email à l'étudiant avec détails\n- Copie automatique au directeur`;
            
            if (cycleActuel > 0) {
                messageConfirmation += `\n\nCycle ${cycleActuel}`;
                if (cycleActuel >= 2) {
                    messageConfirmation += `\n\n⚠️ SITUATION GRAVE : ${cycleActuel == 2 ? '2ème cycle' : cycleActuel + 'ème cycle'}`;
                }
            }
            
            if (!confirm(messageConfirmation)) {
                return;
            }
            
            const formData = new FormData();
            formData.append('action', 'envoyer_avertissement');
            formData.append('etudiant_id', etudiantId);
            
            fetch('conseil_discipline.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    showMessage(data.message, 'success');
                    removeStudentRow(etudiantId, 'avertissement');
                } else {
                    showMessage(data.message, 'danger');
                }
            })
            .catch(error => {
                console.error('Erreur:', error);
                showMessage('Erreur de connexion au serveur', 'danger');
            });
        }
        
        function envoyerConseil(etudiantId, nomEtudiant, numeroConseil, cycleActuel) {
            let messageConfirmation = `Voulez-vous envoyer la ${numeroConseil == 1 ? "1ère" : numeroConseil + "ème"} convocation à ${nomEtudiant} ?\n\n- 6 JOURS d'absence TOTALES (justifiées ou non)\n- Convocation chez le directeur\n- Copie automatique au directeur\n\n🚨 IMPORTANT : Cette convocation marque la fin du Cycle ${cycleActuel}`;
            
            if (!confirm(messageConfirmation)) {
                return;
            }
            
            const formData = new FormData();
            formData.append('action', 'envoyer_conseil');
            formData.append('etudiant_id', etudiantId);
            
            fetch('conseil_discipline.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    showMessage(data.message, 'success');
                    removeStudentRow(etudiantId, 'conseil');
                } else {
                    showMessage(data.message, 'danger');
                }
            })
            .catch(error => {
                console.error('Erreur:', error);
                showMessage('Erreur de connexion au serveur', 'danger');
            });
        }
        
        function removeStudentRow(etudiantId, type) {
            const row = document.getElementById(`${type}-${etudiantId}`);
            if (row) {
                row.style.transition = 'all 0.5s ease';
                row.style.opacity = '0';
                row.style.transform = 'translateX(-100%)';
                
                setTimeout(() => {
                    row.remove();
                    checkEmptyState(type);
                }, 500);
            }
        }
        
        function checkEmptyState(type) {
            const tableBody = document.getElementById(`${type}Table`);
            if (tableBody && tableBody.children.length === 0) {
                // Recharger la page pour mettre à jour les compteurs
                setTimeout(() => {
                    location.reload();
                }, 1000);
            }
        }
        
        function showMessage(message, type) {
            const messageContainer = document.getElementById('message-container');
            const alertDiv = document.createElement('div');
            alertDiv.className = `alert alert-${type} alert-dismissible fade show`;
            alertDiv.innerHTML = `
                <i class="fas ${type === 'success' ? 'fa-check-circle' : 'fa-exclamation-circle'} me-2"></i>
                ${message}
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            `;
            messageContainer.appendChild(alertDiv);
            
            setTimeout(() => {
                if (alertDiv.parentNode) {
                    alertDiv.remove();
                }
            }, 5000);
        }

        document.addEventListener('DOMContentLoaded', function() {
            console.log('Système d\'avertissements et convocation chargé - LOGIQUE JOURS');
            console.log('1 absence matin = 1 jour');
            console.log('1 absence après-midi = 1 jour');
            console.log('1 absence matin+après-midi = 1 jour');
        });
    </script>
</body>
</html>