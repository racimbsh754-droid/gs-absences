<?php
session_start();
require_once "config/database.php";

$database = new Database();
$db = $database->getConnection();

// Vérifier et ajouter la colonne traite_cycle si elle n'existe pas
try {
    $check_column = $db->query("SHOW COLUMNS FROM absences LIKE 'traite_cycle'");
    if ($check_column->rowCount() == 0) {
        $db->exec("ALTER TABLE absences ADD COLUMN traite_cycle TINYINT(1) DEFAULT 0");
        error_log("Colonne traite_cycle ajoutée à la table absences");
    }
} catch (Exception $e) {
    error_log("Erreur vérification colonne traite_cycle: " . $e->getMessage());
}

// Configuration PHPMailer pour l'envoi d'emails
$phpmailer_available = false;
$smtp_config_ready = false;

try {
    if (file_exists('vendor/autoload.php')) {
        require_once 'vendor/autoload.php';
        $phpmailer_available = true;
        
        // Test de configuration SMTP
        $mail = new PHPMailer\PHPMailer\PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = 'smtp.gmail.com';
        $mail->SMTPAuth = true;
        $mail->Username = 'paramedicalecne@gmail.com';
        $mail->Password = 'admp mtmf shno pggi';
        $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = 587;
        $mail->SMTPDebug = 0;
        
        // Configuration de l'encodage
        $mail->CharSet = 'UTF-8';
        $mail->Encoding = 'base64';
        
        // Test rapide de connexion
        $mail->smtpConnect();
        $mail->smtpClose();
        $smtp_config_ready = true;
        
    }
} catch (Exception $e) {
    error_log("Configuration SMTP: " . $e->getMessage());
    $smtp_config_ready = false;
}

// Configuration email - TOUS LES EMAILS ENVOYÉS DEPUIS paramedicalecne@gmail.com
$config_email_institut = [
    'smtp_host' => 'smtp.gmail.com',
    'smtp_port' => 587,
    'smtp_username' => 'paramedicalecne@gmail.com',
    'smtp_password' => 'admp mtmf shno pggi',
    'from_email' => 'paramedicalecne@gmail.com',
    'from_name' => 'Institut de Formation Paramédicale',
    'reply_to' => 'paramedicalecne@gmail.com',
    'directeur_email' => 'infspm25000@gmail.com'  // Email du directeur
];

// Gestion des filtres de date
$date_du = isset($_POST['date_du']) ? $_POST['date_du'] : date('Y-m-01');
$date_au = isset($_POST['date_au']) ? $_POST['date_au'] : date('Y-m-d');

// Variable pour afficher la consultation des avertissements
$show_consultation = isset($_GET['consultation']) && $_GET['consultation'] == 'true';

// REQUÊTE pour détecter les absences récurrentes
$query = "
    SELECT 
        e.id,
        e.matricule,
        e.nom,
        e.prenom,
        e.email,
        s.nom as specialite_nom,
        an.nom as annee_nom,
        DAYNAME(ab.date_absence) as jour_semaine,
        p.nom as periode_nom,
        COUNT(DISTINCT ab.date_absence) as nb_absences_total,
        GROUP_CONCAT(DISTINCT DATE_FORMAT(ab.date_absence, '%d/%m/%Y') ORDER BY ab.date_absence DESC SEPARATOR ', ') as dates_absences,
        MIN(ab.date_absence) as premiere_absence,
        MAX(ab.date_absence) as derniere_absence,
        DATEDIFF(MAX(ab.date_absence), MIN(ab.date_absence)) as ecart_jours
    FROM etudiants e
    JOIN absences ab ON e.id = ab.etudiant_id
    JOIN periodes p ON ab.periode_id = p.id
    JOIN specialites s ON e.specialite_id = s.id
    JOIN annees_etude an ON e.annee_etude_id = an.id
    WHERE e.est_radie = 0
    AND ab.est_justifie = 0
    AND ab.date_absence BETWEEN ? AND ?
    GROUP BY e.id, e.matricule, e.nom, e.prenom, e.email, s.nom, an.nom, DAYNAME(ab.date_absence), p.nom
    HAVING COUNT(DISTINCT ab.date_absence) >= 2
    ORDER BY COUNT(DISTINCT ab.date_absence) DESC, ecart_jours ASC, e.nom, e.prenom
";

$stmt = $db->prepare($query);
$stmt->execute([$date_du, $date_au]);
$absences_recurrentes = $stmt->fetchAll(PDO::FETCH_ASSOC);

// FONCTIONS NECESSAIRES
// Fonction pour traduire les jours en français
function traduireJour($jour_anglais) {
    $jours = [
        'Monday' => 'Lundi',
        'Tuesday' => 'Mardi',
        'Wednesday' => 'Mercredi',
        'Thursday' => 'Jeudi',
        'Friday' => 'Vendredi',
        'Saturday' => 'Samedi',
        'Sunday' => 'Dimanche'
    ];
    return $jours[$jour_anglais] ?? $jour_anglais;
}

// Fonction pour calculer le niveau d'alerte
function getNiveauAlerte($nb_absences, $ecart_jours) {
    if ($nb_absences >= 4) return 'danger';
    if ($nb_absences >= 3) return 'warning';
    return 'info';
}

// Fonction pour calculer la fréquence
function calculerFrequence($premiere, $derniere, $nb_absences) {
    if ($nb_absences < 2) return 'Occasionnelle';
    
    $diff_jours = (strtotime($derniere) - strtotime($premiere)) / (60 * 60 * 24);
    if ($diff_jours == 0) return 'Meme jour';
    
    $frequence = $diff_jours / ($nb_absences - 1);
    
    if ($frequence <= 8) return 'Hebdomadaire';
    if ($frequence <= 15) return 'Bi-hebdomadaire';
    if ($frequence <= 35) return 'Mensuelle';
    return 'Occasionnelle';
}

// Fonction pour calculer le pourcentage de régularité
function calculerRegularite($nb_absences, $ecart_jours) {
    if ($ecart_jours == 0) return 100;
    
    $semaines = $ecart_jours / 7;
    if ($semaines < 1) return 100;
    
    $regularite = ($nb_absences / $semaines) * 100;
    return min(100, round($regularite));
}

// Fonction pour vérifier et créer la table envois_avertissement avec la colonne cycle
function verifierTableEnvoisAvertissement($db) {
    try {
        // Vérifier si la table existe
        $check_table = $db->query("SHOW TABLES LIKE 'envois_avertissement'");
        if ($check_table->rowCount() == 0) {
            // Créer la table
            $create_table_sql = "
                CREATE TABLE envois_avertissement (
                    id INT PRIMARY KEY AUTO_INCREMENT,
                    etudiant_id INT NOT NULL,
                    type ENUM('avertissement_absence_recurrente', 'convocation_absence_recurrente') NOT NULL,
                    date_envoi DATETIME NOT NULL,
                    cycle INT NOT NULL DEFAULT 1,
                    jour_semaine VARCHAR(20),
                    periode_nom VARCHAR(50),
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (etudiant_id) REFERENCES etudiants(id) ON DELETE CASCADE
                )
            ";
            $db->exec($create_table_sql);
            error_log("Table envois_avertissement créée avec colonne cycle");
            return true;
        }
        
        // Vérifier si la colonne cycle existe
        $check_cycle = $db->query("SHOW COLUMNS FROM envois_avertissement LIKE 'cycle'");
        if ($check_cycle->rowCount() == 0) {
            // Ajouter la colonne cycle
            $db->exec("ALTER TABLE envois_avertissement ADD COLUMN cycle INT NOT NULL DEFAULT 1 AFTER date_envoi");
            error_log("Colonne cycle ajoutée à la table envois_avertissement");
        }
        
        // Vérifier si la colonne jour_semaine existe
        $check_jour = $db->query("SHOW COLUMNS FROM envois_avertissement LIKE 'jour_semaine'");
        if ($check_jour->rowCount() == 0) {
            // Ajouter les colonnes jour_semaine et periode_nom
            $db->exec("ALTER TABLE envois_avertissement 
                      ADD COLUMN jour_semaine VARCHAR(20) AFTER cycle,
                      ADD COLUMN periode_nom VARCHAR(50) AFTER jour_semaine");
            error_log("Colonnes jour_semaine et periode_nom ajoutées");
        }
        
        return true;
    } catch (Exception $e) {
        error_log("Erreur vérification table envois_avertissement: " . $e->getMessage());
        return false;
    }
}

// Vérifier et créer la table au début
verifierTableEnvoisAvertissement($db);

// Fonction pour enregistrer l'envoi d'avertissement avec cycle
function enregistrerEnvoiAvertissement($db, $etudiant_id, $type, $cycle = 1, $jour_semaine = null, $periode_nom = null) {
    $query = "INSERT INTO envois_avertissement (etudiant_id, type, date_envoi, cycle, jour_semaine, periode_nom) 
              VALUES (?, ?, NOW(), ?, ?, ?)";
    $stmt = $db->prepare($query);
    return $stmt->execute([$etudiant_id, $type, $cycle, $jour_semaine, $periode_nom]);
}

// Fonction pour obtenir le cycle actuel pour un motif spécifique
function getCycleActuel($db, $etudiant_id, $jour_semaine = null, $periode_nom = null) {
    try {
        if ($jour_semaine && $periode_nom) {
            // Pour un motif spécifique
            $query = "SELECT MAX(cycle) as max_cycle FROM envois_avertissement 
                      WHERE etudiant_id = ? AND jour_semaine = ? AND periode_nom = ?";
            $stmt = $db->prepare($query);
            $stmt->execute([$etudiant_id, $jour_semaine, $periode_nom]);
        } else {
            // Pour l'étudiant en général
            $query = "SELECT MAX(cycle) as max_cycle FROM envois_avertissement WHERE etudiant_id = ?";
            $stmt = $db->prepare($query);
            $stmt->execute([$etudiant_id]);
        }
        
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$result || $result['max_cycle'] === null) {
            return 0;
        }
        
        return (int)$result['max_cycle'];
    } catch (Exception $e) {
        error_log("Erreur getCycleActuel: " . $e->getMessage());
        return 0;
    }
}

// Fonction pour obtenir le DERNIER type d'avertissement envoyé pour un motif spécifique
function getDernierAvertissementEnvoye($db, $etudiant_id, $jour_semaine = null, $periode_nom = null) {
    try {
        if ($jour_semaine && $periode_nom) {
            // Pour un motif spécifique
            $query = "SELECT type, cycle, jour_semaine, periode_nom FROM envois_avertissement 
                      WHERE etudiant_id = ? AND jour_semaine = ? AND periode_nom = ? 
                      ORDER BY date_envoi DESC LIMIT 1";
            $stmt = $db->prepare($query);
            $stmt->execute([$etudiant_id, $jour_semaine, $periode_nom]);
        } else {
            // Pour l'étudiant en général
            $query = "SELECT type, cycle, jour_semaine, periode_nom FROM envois_avertissement 
                      WHERE etudiant_id = ? 
                      ORDER BY date_envoi DESC LIMIT 1";
            $stmt = $db->prepare($query);
            $stmt->execute([$etudiant_id]);
        }
        
        return $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        error_log("Erreur getDernierAvertissementEnvoye: " . $e->getMessage());
        return false;
    }
}

// Fonction pour compter les absences NON TRAITÉES pour un étudiant spécifique
function compterAbsencesNonTraitees($db, $etudiant_id, $jour_semaine, $periode_nom) {
    $query = "SELECT COUNT(*) as nb_absences_non_traitees
              FROM absences ab
              JOIN periodes p ON ab.periode_id = p.id
              WHERE ab.etudiant_id = ?
              AND DAYNAME(ab.date_absence) = ?
              AND p.nom = ?
              AND ab.est_justifie = 0
              AND ab.traite_cycle = 0
              AND ab.date_absence >= DATE_SUB(CURDATE(), INTERVAL 90 DAY)";  // 3 derniers mois
    
    $stmt = $db->prepare($query);
    $stmt->execute([$etudiant_id, $jour_semaine, $periode_nom]);
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    
    return $result ? (int)$result['nb_absences_non_traitees'] : 0;
}

// Fonction pour compter les absences APRÈS le dernier avertissement
function compterAbsencesApresAvertissement($db, $etudiant_id, $jour_semaine, $periode_nom, $dernier_avertissement_date) {
    if (!$dernier_avertissement_date) {
        return compterAbsencesNonTraitees($db, $etudiant_id, $jour_semaine, $periode_nom);
    }
    
    $query = "SELECT COUNT(*) as nb_absences
              FROM absences ab
              JOIN periodes p ON ab.periode_id = p.id
              WHERE ab.etudiant_id = ?
              AND DAYNAME(ab.date_absence) = ?
              AND p.nom = ?
              AND ab.est_justifie = 0
              AND ab.date_absence > ?";
    
    $stmt = $db->prepare($query);
    $stmt->execute([$etudiant_id, $jour_semaine, $periode_nom, $dernier_avertissement_date]);
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    
    return $result ? (int)$result['nb_absences'] : 0;
}

// Fonction pour marquer uniquement les absences récentes comme traitées après avertissement
function marquerAbsencesAvertissementTraitees($db, $etudiant_id, $jour_semaine, $periode_nom, $limite = 3) {
    try {
        // Récupérer les X absences les plus récentes pour cet étudiant, ce jour et cette période
        $query_select = "
            SELECT ab.id 
            FROM absences ab
            JOIN periodes p ON ab.periode_id = p.id
            WHERE ab.etudiant_id = ? 
            AND DAYNAME(ab.date_absence) = ?
            AND p.nom = ?
            AND ab.est_justifie = 0
            AND ab.traite_cycle = 0
            ORDER BY ab.date_absence DESC
            LIMIT ?
        ";
        
        $stmt_select = $db->prepare($query_select);
        $stmt_select->execute([$etudiant_id, $jour_semaine, $periode_nom, $limite]);
        $absences_ids = $stmt_select->fetchAll(PDO::FETCH_COLUMN);
        
        if (empty($absences_ids)) {
            return false;
        }
        
        // Marquer uniquement ces absences comme traitées
        $placeholders = implode(',', array_fill(0, count($absences_ids), '?'));
        $query_update = "UPDATE absences SET traite_cycle = 1 WHERE id IN ($placeholders)";
        $stmt_update = $db->prepare($query_update);
        $stmt_update->execute($absences_ids);
        
        error_log("Absences marquées comme traitées (avertissement): " . implode(',', $absences_ids) . " pour $jour_semaine $periode_nom");
        return true;
        
    } catch (Exception $e) {
        error_log("Erreur marquerAbsencesAvertissementTraitees: " . $e->getMessage());
        return false;
    }
}

// Fonction pour réinitialiser le compteur d'absences après convocation (UNIQUEMENT pour le motif concerné)
function reinitialiserCompteurAbsences($db, $etudiant_id, $jour_semaine, $periode_nom) {
    try {
        // Récupérer les 4 absences les plus récentes pour cet étudiant, ce jour et cette période
        $query_select = "
            SELECT ab.id 
            FROM absences ab
            JOIN periodes p ON ab.periode_id = p.id
            WHERE ab.etudiant_id = ? 
            AND DAYNAME(ab.date_absence) = ?
            AND p.nom = ?
            AND ab.est_justifie = 0
            AND ab.traite_cycle = 0
            ORDER BY ab.date_absence DESC
            LIMIT 4
        ";
        
        $stmt_select = $db->prepare($query_select);
        $stmt_select->execute([$etudiant_id, $jour_semaine, $periode_nom]);
        $absences_ids = $stmt_select->fetchAll(PDO::FETCH_COLUMN);
        
        if (empty($absences_ids)) {
            return false;
        }
        
        // Marquer uniquement ces 4 absences comme traitées
        $placeholders = implode(',', array_fill(0, count($absences_ids), '?'));
        $query_update = "UPDATE absences SET traite_cycle = 1 WHERE id IN ($placeholders)";
        $stmt_update = $db->prepare($query_update);
        $stmt_update->execute($absences_ids);
        
        error_log("Absences réinitialisées (convocation): " . implode(',', $absences_ids) . " pour $jour_semaine $periode_nom");
        return true;
        
    } catch (Exception $e) {
        error_log("Erreur reinitialiserCompteurAbsences: " . $e->getMessage());
        return false;
    }
}

// Fonction pour envoyer un email d'avertissement à l'étudiant
function envoyerAvertissementAbsenceRecurrente($etudiant, $details_absences, $config, $cycle = 1) {
    try {
        $mail = new PHPMailer\PHPMailer\PHPMailer(true);
        
        // Configuration du serveur SMTP
        $mail->isSMTP();
        $mail->Host = $config['smtp_host'];
        $mail->SMTPAuth = true;
        $mail->Username = $config['smtp_username'];
        $mail->Password = $config['smtp_password'];
        $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = $config['smtp_port'];
        $mail->SMTPDebug = 0;
        
        // Configuration de l'encodage UTF-8
        $mail->CharSet = 'UTF-8';
        $mail->Encoding = 'base64';
        
        // Expéditeur et destinataire
        $mail->setFrom($config['from_email'], $config['from_name']);
        
        // Vérifier si l'email de l'étudiant existe
        if (empty($etudiant['email'])) {
            error_log("Email etudiant non trouve pour: " . $etudiant['nom'] . " " . $etudiant['prenom']);
            return false;
        }
        
        $mail->addAddress($etudiant['email']);
        $mail->addReplyTo($config['reply_to'], $config['from_name']);
        
        // Contenu de l'email
        $mail->isHTML(true);
        $mail->Subject = "AVERTISSEMENT CYCLE $cycle - Absences repetees - " . $etudiant['prenom'] . " " . $etudiant['nom'];
        
        $message = "
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset='UTF-8'>
            <style>
                body { font-family: Arial, sans-serif; line-height: 1.6; color: #333; }
                .container { max-width: 600px; margin: 0 auto; padding: 20px; }
                .header { background: #e74c3c; color: white; padding: 20px; text-align: center; }
                .content { background: #f9f9f9; padding: 20px; }
                .warning { background: #fff3cd; border: 1px solid #ffc107; padding: 15px; margin: 15px 0; }
                .footer { background: #34495e; color: white; padding: 15px; text-align: center; }
            </style>
        </head>
        <body>
            <div class='container'>
                <div class='header'>
                    <h2>Institut de Formation Paramédicale</h2>
                    <h3>AVERTISSEMENT OFFICIEL - CYCLE $cycle</h3>
                </div>
                <div class='content'>
                    <p>Cher(e) <strong>{$etudiant['prenom']} {$etudiant['nom']}</strong>,</p>
                    
                    <div class='warning'>
                        <h4 style='color: #e74c3c;'>⚠️ ATTENTION - RISQUE DE DISPENSE DE MODULE</h4>
                        <p>Nous constatons que vous avez accumulé <strong>{$etudiant['nb_absences']} absences non justifiées</strong> le meme jour et meme periode.</p>
                    </div>
                    
                    <p><strong>Detail de vos absences repetees :</strong></p>
                    <ul>
        ";
        
        foreach($details_absences as $absence) {
            $message .= "<li>" . date('d/m/Y', strtotime($absence['date_absence'])) . " - {$absence['periode_nom']}</li>";
        }
        
        $message .= "
                    </ul>
                    
                    <p><strong>Consequence grave :</strong></p>
                    <p>Conformément au règlement intérieur, <strong>vous risquez d'être dispensé(e) du module concerné</strong> en cas de nouvelles absences non justifiées.</p>
                    
                    <p>Nous vous invitons à :</p>
                    <ul>
                        <li>Justifier vos absences auprès du service administratif</li>
                        <li>Contacter votre responsable de formation</li>
                        <li>Respecter votre contrat de formation</li>
                    </ul>
                    
                    <p>Cordialement,<br>
                    <strong>La Direction</strong><br>
                    Institut de Formation Paramédicale</p>
                </div>
                <div class='footer'>
                    <p>Cet email est envoyé automatiquement. Merci de ne pas y répondre.</p>
                </div>
            </div>
        </body>
        </html>
        ";
        
        $mail->Body = $message;
        $mail->AltBody = strip_tags($message);
        
        $mail->send();
        error_log("Email avertissement cycle $cycle envoyé à: " . $etudiant['email']);
        return true;
        
    } catch (Exception $e) {
        error_log("Erreur envoi email avertissement: " . $e->getMessage());
        return false;
    }
}

// Fonction pour envoyer un email d'information au directeur
function envoyerEmailDirecteurAbsenceRecurrente($etudiant, $details_absences, $config, $cycle = 1) {
    try {
        $mail = new PHPMailer\PHPMailer\PHPMailer(true);
        
        // Configuration du serveur SMTP
        $mail->isSMTP();
        $mail->Host = $config['smtp_host'];
        $mail->SMTPAuth = true;
        $mail->Username = $config['smtp_username'];
        $mail->Password = $config['smtp_password'];
        $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = $config['smtp_port'];
        $mail->SMTPDebug = 0;
        
        // Configuration de l'encodage UTF-8
        $mail->CharSet = 'UTF-8';
        $mail->Encoding = 'base64';
        
        // Expéditeur et destinataire
        $mail->setFrom($config['from_email'], $config['from_name']);
        $mail->addAddress($config['directeur_email']);
        $mail->addReplyTo($config['reply_to'], $config['from_name']);
        
        // Contenu de l'email
        $mail->isHTML(true);
        $mail->Subject = "ALERTE CYCLE $cycle - " . $etudiant['prenom'] . " " . $etudiant['nom'] . " - " . $etudiant['nb_absences'] . " absences repetees";
        
        $message = "
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset='UTF-8'>
            <style>
                body { font-family: Arial, sans-serif; line-height: 1.6; color: #333; }
                .container { max-width: 600px; margin: 0 auto; padding: 20px; }
                .header { background: #e74c3c; color: white; padding: 20px; text-align: center; }
                .content { background: #f9f9f9; padding: 20px; }
                .alert { background: #ffebee; border: 1px solid #e74c3c; padding: 15px; margin: 15px 0; }
            </style>
        </head>
        <body>
            <div class='container'>
                <div class='header'>
                    <h2>Institut de Formation Paramédicale</h2>
                    <h3>INFORMATION DIRECTEUR - CYCLE $cycle</h3>
                </div>
                <div class='content'>
                    <div class='alert'>
                        <h4 style='color: #e74c3c;'>🚨 AVERTISSEMENT ENVOYÉ À L'ÉTUDIANT</h4>
                        <p><strong>{$etudiant['prenom']} {$etudiant['nom']}</strong> a reçu un avertissement pour <strong>{$etudiant['nb_absences']} absences non justifiées</strong> le meme jour et meme periode.</p>
                    </div>
                    
                    <p><strong>Informations de l'étudiant :</strong></p>
                    <ul>
                        <li><strong>Matricule :</strong> {$etudiant['matricule']}</li>
                        <li><strong>Email :</strong> {$etudiant['email']}</li>
                        <li><strong>Specialite :</strong> {$etudiant['specialite_nom']}</li>
                        <li><strong>Annee :</strong> {$etudiant['annee_nom']}</li>
                        <li><strong>Cycle actuel :</strong> $cycle</li>
                    </ul>
                    
                    <p><strong>Detail des absences repetees :</strong></p>
                    <ul>
        ";
        
        foreach($details_absences as $absence) {
            $message .= "<li>" . date('d/m/Y', strtotime($absence['date_absence'])) . " - {$absence['periode_nom']}</li>";
        }
        
        $message .= "
                    </ul>
                    
                    <p><strong>Action entreprise :</strong></p>
                    <p>Un avertissement a été envoyé à l'étudiant l'informant du <strong>risque de dispense du module</strong>.</p>
                    
                    <p><strong>Prochaine etape :</strong></p>
                    <p>Si l'étudiant s'absente à nouveau, il recevra une convocation à la 4ème absence et le compteur sera réinitialisé.</p>
                    
                    <p>Cordialement,<br>
                    <strong>Système de Gestion des Absences</strong></p>
                </div>
            </div>
        </body>
        </html>
        ";
        
        $mail->Body = $message;
        $mail->AltBody = strip_tags($message);
        
        $mail->send();
        error_log("Email directeur cycle $cycle envoyé à: " . $config['directeur_email']);
        return true;
        
    } catch (Exception $e) {
        error_log("Erreur envoi email directeur: " . $e->getMessage());
        return false;
    }
}

// Fonction pour envoyer une convocation à l'étudiant
function envoyerConvocationEtudiant($etudiant, $details_absences, $config, $cycle = 1) {
    try {
        $mail = new PHPMailer\PHPMailer\PHPMailer(true);
        
        // Configuration du serveur SMTP
        $mail->isSMTP();
        $mail->Host = $config['smtp_host'];
        $mail->SMTPAuth = true;
        $mail->Username = $config['smtp_username'];
        $mail->Password = $config['smtp_password'];
        $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = $config['smtp_port'];
        $mail->SMTPDebug = 0;
        
        // Configuration de l'encodage UTF-8
        $mail->CharSet = 'UTF-8';
        $mail->Encoding = 'base64';
        
        // Expéditeur et destinataire
        $mail->setFrom($config['from_email'], $config['from_name']);
        $mail->addAddress($etudiant['email']);
        $mail->addReplyTo($config['reply_to'], $config['from_name']);
        
        // Contenu de l'email
        $mail->isHTML(true);
        $mail->Subject = "CONVOCATION CYCLE $cycle - Absences repetees - " . $etudiant['prenom'] . " " . $etudiant['nom'];
        
        $message = "
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset='UTF-8'>
            <style>
                body { font-family: Arial, sans-serif; line-height: 1.6; color: #333; }
                .container { max-width: 600px; margin: 0 auto; padding: 20px; }
                .header { background: #dc3545; color: white; padding: 20px; text-align: center; }
                .content { background: #f9f9f9; padding: 20px; }
                .urgent { background: #ffebee; border: 1px solid #dc3545; padding: 15px; margin: 15px 0; }
            </style>
        </head>
        <body>
            <div class='container'>
                <div class='header'>
                    <h2>Institut de Formation Paramédicale</h2>
                    <h3>CONVOCATION OFFICIELLE - CYCLE $cycle</h3>
                </div>
                <div class='content'>
                    <p>Cher(e) <strong>{$etudiant['prenom']} {$etudiant['nom']}</strong>,</p>
                    
                    <div class='urgent'>
                        <h4 style='color: #dc3545;'>🚨 CONVOCATION URGENTE</h4>
                        <p>Vous êtes convoqué(e) pour <strong>{$etudiant['nb_absences']} absences non justifiées</strong> le meme jour et meme periode.</p>
                    </div>
                    
                    <p><strong>Detail de vos absences :</strong></p>
                    <ul>
        ";
        
        foreach($details_absences as $absence) {
            $message .= "<li>" . date('d/m/Y', strtotime($absence['date_absence'])) . " - {$absence['periode_nom']}</li>";
        }
        
        $message .= "
                    </ul>
                    
                    <p><strong>Vous êtes convoqué(e) :</strong></p>
                    <ul>
                        <li><strong>Date :</strong> " . date('d/m/Y', strtotime('+2 days')) . "</li>
                        <li><strong>Heure :</strong> 14h00</li>
                        <li><strong>Lieu :</strong> Bureau du Directeur</li>
                        <li><strong>Objet :</strong> Entretien disciplinaire pour absences repetees</li>
                    </ul>
                    
                    <p><strong>Consequences :</strong></p>
                    <p>Votre présence est <strong>obligatoire</strong>. En cas d'absence, des sanctions disciplinaires seront appliquées.</p>
                    
                    <p><strong>Note importante :</strong></p>
                    <p>Le compteur d'absences est maintenant réinitialisé. Vous démarrez un nouveau cycle.</p>
                    
                    <p>Cordialement,<br>
                    <strong>La Direction</strong><br>
                    Institut de Formation Paramédicale</p>
                </div>
            </div>
        </body>
        </html>
        ";
        
        $mail->Body = $message;
        $mail->AltBody = strip_tags($message);
        
        $mail->send();
        error_log("Convocation cycle $cycle envoyée à: " . $etudiant['email']);
        return true;
        
    } catch (Exception $e) {
        error_log("Erreur envoi convocation: " . $e->getMessage());
        return false;
    }
}

// Fonction pour envoyer l'email de convocation au directeur
function envoyerEmailConvocationDirecteur($etudiant, $details_absences, $config, $cycle = 1) {
    try {
        $mail = new PHPMailer\PHPMailer\PHPMailer(true);
        
        // Configuration du serveur SMTP
        $mail->isSMTP();
        $mail->Host = $config['smtp_host'];
        $mail->SMTPAuth = true;
        $mail->Username = $config['smtp_username'];
        $mail->Password = $config['smtp_password'];
        $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = $config['smtp_port'];
        $mail->SMTPDebug = 0;
        
        // Configuration de l'encodage UTF-8
        $mail->CharSet = 'UTF-8';
        $mail->Encoding = 'base64';
        
        // Expéditeur et destinataire
        $mail->setFrom($config['from_email'], $config['from_name']);
        $mail->addAddress($config['directeur_email']);
        $mail->addReplyTo($config['reply_to'], $config['from_name']);
        
        // Contenu de l'email
        $mail->isHTML(true);
        $mail->Subject = "CONVOCATION CYCLE $cycle - " . $etudiant['prenom'] . " " . $etudiant['nom'] . " - Compteur reinitialise";

        $message = "
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset='UTF-8'>
            <style>
                body { font-family: Arial, sans-serif; line-height: 1.6; color: #333; }
                .container { max-width: 600px; margin: 0 auto; padding: 20px; }
                .header { background: #dc3545; color: white; padding: 20px; text-align: center; }
                .content { background: #f9f9f9; padding: 20px; }
                .info { background: #e3f2fd; border: 1px solid #2196f3; padding: 15px; margin: 15px 0; }
            </style>
        </head>
        <body>
            <div class='container'>
                <div class='header'>
                    <h2>Institut de Formation Paramédicale</h2>
                    <h3>INFORMATION CONVOCATION - CYCLE $cycle</h3>
                </div>
                <div class='content'>
                    <div class='info'>
                        <h4 style='color: #dc3545;'>📋 CONVOCATION ENVOYÉE - COMPTEUR RÉINITIALISÉ</h4>
                        <p>Une convocation a été envoyée à <strong>{$etudiant['prenom']} {$etudiant['nom']}</strong> et le compteur d'absences a été réinitialisé.</p>
                    </div>
                    
                    <p><strong>Informations de l'étudiant :</strong></p>
                    <ul>
                        <li><strong>Matricule :</strong> {$etudiant['matricule']}</li>
                        <li><strong>Email :</strong> {$etudiant['email']}</li>
                        <li><strong>Specialite :</strong> {$etudiant['specialite_nom']}</li>
                        <li><strong>Annee :</strong> {$etudiant['annee_nom']}</li>
                        <li><strong>Nombre d'absences :</strong> {$etudiant['nb_absences']}</li>
                        <li><strong>Cycle terminé :</strong> $cycle</li>
                        <li><strong>Nouveau cycle :</strong> " . ($cycle + 1) . "</li>
                    </ul>
                    
                    <p><strong>Detail des absences :</strong></p>
                    <ul>
        ";
        
        foreach($details_absences as $absence) {
            $message .= "<li>" . date('d/m/Y', strtotime($absence['date_absence'])) . " - {$absence['periode_nom']}</li>";
        }
        
        $message .= "
                    </ul>
                    
                    <p><strong>Details de la convocation :</strong></p>
                    <ul>
                        <li><strong>Date :</strong> " . date('d/m/Y', strtotime('+2 days')) . "</li>
                        <li><strong>Heure :</strong> 14h00</li>
                        <li><strong>Lieu :</strong> Bureau du Directeur</li>
                        <li><strong>Objet :</strong> Entretien disciplinaire</li>
                    </ul>
                    
                    <p><strong>Action :</strong></p>
                    <p>Le compteur d'absences a été réinitialisé. L'étudiant démarre maintenant le cycle " . ($cycle + 1) . ".</p>
                    
                    <p><strong>Système de cycles :</strong></p>
                    <p>L'étudiant pourra recevoir à nouveau :
                    <br>1. Avertissement à la 3ème absence du nouveau cycle
                    <br>2. Convocation à la 4ème absence du nouveau cycle
                    <br>3. Réinitialisation du compteur
                    <br>...et ainsi de suite de manière infinie.</p>
                    
                    <p>Cordialement,<br>
                    <strong>Système de Gestion des Absences</strong></p>
                </div>
            </div>
        </body>
        </html>
        ";
        
        $mail->Body = $message;
        $mail->AltBody = strip_tags($message);
        
        $mail->send();
        error_log("Email convocation directeur cycle $cycle envoyé à: " . $config['directeur_email']);
        return true;
        
    } catch (Exception $e) {
        error_log("Erreur envoi email convocation directeur: " . $e->getMessage());
        return false;
    }
}

// Traitement de l'envoi d'avertissement
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json');
    
    if ($_POST['action'] == 'envoyer_avertissement_recurrent') {
        $etudiant_id = $_POST['etudiant_id'];
        $jour_semaine = $_POST['jour_semaine'];
        $periode_nom = $_POST['periode_nom'];
        
        error_log("Tentative d'envoi d'avertissement pour etudiant: " . $etudiant_id . " - " . $jour_semaine . " " . $periode_nom);
        
        // Récupérer les informations complètes de l'étudiant
        $query_etudiant = "
            SELECT e.*, s.nom as specialite_nom, an.nom as annee_nom
            FROM etudiants e
            LEFT JOIN specialites s ON e.specialite_id = s.id
            LEFT JOIN annees_etude an ON e.annee_etude_id = an.id
            WHERE e.id = ?
        ";
        
        $stmt_etudiant = $db->prepare($query_etudiant);
        $stmt_etudiant->execute([$etudiant_id]);
        $etudiant = $stmt_etudiant->fetch(PDO::FETCH_ASSOC);
        
        if (!$etudiant) {
            echo json_encode([
                'success' => false,
                'message' => '❌ Étudiant non trouvé'
            ]);
            exit();
        }
        
        // Récupérer les détails des absences NON TRAITÉES (3 derniers mois)
        $query_absences = "
            SELECT ab.date_absence, p.nom as periode_nom
            FROM absences ab
            JOIN periodes p ON ab.periode_id = p.id
            WHERE ab.etudiant_id = ?
            AND DAYNAME(ab.date_absence) = ?
            AND p.nom = ?
            AND ab.est_justifie = 0
            AND ab.traite_cycle = 0
            AND ab.date_absence >= DATE_SUB(CURDATE(), INTERVAL 90 DAY)
            ORDER BY ab.date_absence DESC
        ";
        $stmt_absences = $db->prepare($query_absences);
        $stmt_absences->execute([$etudiant_id, $jour_semaine, $periode_nom]);
        $details_absences = $stmt_absences->fetchAll(PDO::FETCH_ASSOC);
        
        // Ajouter le nombre d'absences à l'étudiant
        $etudiant['nb_absences'] = count($details_absences);
        
        error_log("Details absences non traitées trouvés: " . $etudiant['nb_absences'] . " pour " . $jour_semaine . " " . $periode_nom);
        
        // Vérifier si l'étudiant a un email
        if (empty($etudiant['email'])) {
            echo json_encode([
                'success' => false,
                'message' => '❌ Email de l\'étudiant non renseigné'
            ]);
            exit();
        }
        
        // Calculer le cycle actuel pour ce motif spécifique
        $cycle_actuel = getCycleActuel($db, $etudiant_id, $jour_semaine, $periode_nom) + 1;
        
        // Envoyer l'email à l'étudiant
        $result_etudiant = envoyerAvertissementAbsenceRecurrente($etudiant, $details_absences, $config_email_institut, $cycle_actuel);
        
        // Envoyer l'email au directeur
        $result_directeur = envoyerEmailDirecteurAbsenceRecurrente($etudiant, $details_absences, $config_email_institut, $cycle_actuel);
        
        // Enregistrer l'envoi d'avertissement
        if ($result_etudiant && $result_directeur) {
            enregistrerEnvoiAvertissement($db, $etudiant_id, 'avertissement_absence_recurrente', $cycle_actuel, $jour_semaine, $periode_nom);
            
            // Marquer uniquement les 3 absences les plus récentes comme traitées pour ce motif
            marquerAbsencesAvertissementTraitees($db, $etudiant_id, $jour_semaine, $periode_nom, 3);
            error_log("Avertissement cycle $cycle_actuel envoyé pour $jour_semaine $periode_nom");
        }
        
        if ($result_etudiant && $result_directeur) {
            echo json_encode([
                'success' => true,
                'message' => "✅ Avertissement Cycle $cycle_actuel envoyé à l'étudiant et information transmise au directeur."
            ]);
        } else {
            echo json_encode([
                'success' => false,
                'message' => '❌ Erreur lors de l\'envoi des emails. Verifiez les logs.'
            ]);
        }
        exit();
    }
    
    // Traitement de l'envoi de convocation
    if ($_POST['action'] == 'envoyer_convocation') {
        $etudiant_id = $_POST['etudiant_id'];
        $jour_semaine = $_POST['jour_semaine'];
        $periode_nom = $_POST['periode_nom'];
        
        error_log("Tentative d'envoi de convocation pour etudiant: " . $etudiant_id . " - " . $jour_semaine . " " . $periode_nom);
        
        // Récupérer les informations complètes de l'étudiant
        $query_etudiant = "
            SELECT e.*, s.nom as specialite_nom, an.nom as annee_nom
            FROM etudiants e
            LEFT JOIN specialites s ON e.specialite_id = s.id
            LEFT JOIN annees_etude an ON e.annee_etude_id = an.id
            WHERE e.id = ?
        ";
        
        $stmt_etudiant = $db->prepare($query_etudiant);
        $stmt_etudiant->execute([$etudiant_id]);
        $etudiant = $stmt_etudiant->fetch(PDO::FETCH_ASSOC);
        
        if (!$etudiant) {
            echo json_encode([
                'success' => false,
                'message' => '❌ Étudiant non trouvé'
            ]);
            exit();
        }
        
        // Récupérer les détails des absences NON TRAITÉES (3 derniers mois)
        $query_absences = "
            SELECT ab.date_absence, p.nom as periode_nom
            FROM absences ab
            JOIN periodes p ON ab.periode_id = p.id
            WHERE ab.etudiant_id = ?
            AND DAYNAME(ab.date_absence) = ?
            AND p.nom = ?
            AND ab.est_justifie = 0
            AND ab.traite_cycle = 0
            AND ab.date_absence >= DATE_SUB(CURDATE(), INTERVAL 90 DAY)
            ORDER BY ab.date_absence DESC
        ";
        $stmt_absences = $db->prepare($query_absences);
        $stmt_absences->execute([$etudiant_id, $jour_semaine, $periode_nom]);
        $details_absences = $stmt_absences->fetchAll(PDO::FETCH_ASSOC);
        
        // Ajouter le nombre d'absences à l'étudiant
        $etudiant['nb_absences'] = count($details_absences);
        
        // Vérifier si l'étudiant a un email
        if (empty($etudiant['email'])) {
            echo json_encode([
                'success' => false,
                'message' => '❌ Email de l\'étudiant non renseigné'
            ]);
            exit();
        }
        
        // Calculer le cycle actuel pour ce motif spécifique
        $cycle_actuel = getCycleActuel($db, $etudiant_id, $jour_semaine, $periode_nom);
        $cycle_actuel = $cycle_actuel > 0 ? $cycle_actuel : 1;
        
        // Envoyer la convocation à l'étudiant
        $result_etudiant = envoyerConvocationEtudiant($etudiant, $details_absences, $config_email_institut, $cycle_actuel);
        
        // Envoyer l'email au directeur
        $result_directeur = envoyerEmailConvocationDirecteur($etudiant, $details_absences, $config_email_institut, $cycle_actuel);
        
        // Enregistrer l'envoi de convocation
        if ($result_etudiant && $result_directeur) {
            enregistrerEnvoiAvertissement($db, $etudiant_id, 'convocation_absence_recurrente', $cycle_actuel, $jour_semaine, $periode_nom);
            
            // RÉINITIALISER le compteur d'absences pour ce motif spécifique
            reinitialiserCompteurAbsences($db, $etudiant_id, $jour_semaine, $periode_nom);
            error_log("Convocation cycle $cycle_actuel envoyée pour $jour_semaine $periode_nom, compteur réinitialisé");
        }
        
        if ($result_etudiant && $result_directeur) {
            echo json_encode([
                'success' => true,
                'message' => "✅ Convocation Cycle $cycle_actuel envoyée à l'étudiant et information transmise au directeur. Compteur réinitialisé."
            ]);
        } else {
            echo json_encode([
                'success' => false,
                'message' => '❌ Erreur lors de l\'envoi des convocations. Verifiez les logs.'
            ]);
        }
        exit();
    }
}

// Pour l'affichage initial, on montre toutes les absences récurrentes
$absences_recurrentes_filtrees = $absences_recurrentes;

// Statistiques
$total_etudiants = count($absences_recurrentes_filtrees);
$total_patterns = array_sum(array_column($absences_recurrentes_filtrees, 'nb_absences_total'));
$moyenne_absences = $total_etudiants > 0 ? round($total_patterns / $total_etudiants, 1) : 0;

// Compter par niveau d'alerte
$count_danger = 0;
$count_warning = 0;
$count_info = 0;

foreach($absences_recurrentes_filtrees as $absence) {
    $nb_absences_non_traitees = compterAbsencesNonTraitees($db, $absence['id'], $absence['jour_semaine'], $absence['periode_nom']);
    $niveau = getNiveauAlerte($nb_absences_non_traitees, $absence['ecart_jours']);
    if ($niveau == 'danger') $count_danger++;
    elseif ($niveau == 'warning') $count_warning++;
    else $count_info++;
}
?>

<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Détection des Absences Récurrentes</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        .alert-card {
            border-left: 4px solid;
            transition: all 0.3s ease;
        }
        
        .alert-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 15px rgba(0,0,0,0.1);
        }
        
        .alert-danger {
            border-left-color: #dc3545;
            background: linear-gradient(135deg, #fff, #f8d7da);
        }
        
        .alert-warning {
            border-left-color: #ffc107;
            background: linear-gradient(135deg, #fff, #fff3cd);
        }
        
        .alert-info {
            border-left-color: #0dcaf0;
            background: linear-gradient(135deg, #fff, #d1ecf1);
        }
        
        .stats-card {
            border: none;
            border-radius: 10px;
            box-shadow: 0 4px 15px rgba(0,0,0,0.1);
        }
        
        .pattern-indicator {
            display: inline-block;
            width: 10px;
            height: 10px;
            border-radius: 50%;
            margin-right: 5px;
        }
        
        .pattern-hebdomadaire { background-color: #dc3545; }
        .pattern-bi-hebdomadaire { background-color: #ffc107; }
        .pattern-mensuelle { background-color: #0dcaf0; }
        .pattern-occasionnelle { background-color: #6c757d; }
        
        .progress {
            height: 8px;
        }
        
        .student-avatar {
            width: 40px;
            height: 40px;
            background: linear-gradient(135deg, #667eea, #764ba2);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-weight: bold;
            font-size: 14px;
        }
        
        .auto-refresh-badge {
            animation: pulse 2s infinite;
        }
        
        .btn-avertissement {
            background: linear-gradient(135deg, #e74c3c, #c0392b);
            border: none;
            color: white;
            font-weight: 500;
            padding: 8px 15px;
            border-radius: 6px;
            cursor: pointer;
            transition: all 0.3s ease;
        }
        
        .btn-convocation {
            background: linear-gradient(135deg, #dc3545, #c82333);
            border: none;
            color: white;
            font-weight: 500;
            padding: 8px 15px;
            border-radius: 6px;
            cursor: pointer;
            transition: all 0.3s ease;
        }
        
        .btn-avertissement:hover {
            background: linear-gradient(135deg, #c0392b, #e74c3c);
            transform: translateY(-1px);
        }
        
        .btn-convocation:hover {
            background: linear-gradient(135deg, #c82333, #dc3545);
            transform: translateY(-1px);
        }
        
        .btn-surveillance {
            background: linear-gradient(135deg, #0dcaf0, #0aa2c0);
            border: none;
            color: white;
            font-weight: 500;
            padding: 8px 15px;
            border-radius: 6px;
            cursor: pointer;
            transition: all 0.3s ease;
        }
        
        .btn-surveillance:hover {
            background: linear-gradient(135deg, #0aa2c0, #0dcaf0);
            transform: translateY(-1px);
        }
        
        @keyframes pulse {
            0% { transform: scale(1); }
            50% { transform: scale(1.05); }
            100% { transform: scale(1); }
        }
        
        .tab-content {
            border: 1px solid #dee2e6;
            border-top: none;
            padding: 20px;
        }
        
        .nav-tabs .nav-link.active {
            background-color: #fff;
            border-color: #dee2e6 #dee2e6 #fff;
        }
    </style>
</head>
<body>
    <div class="container mt-4">
        <div class="row">
            <div class="col-12">
                <div class="text-center mb-4">
                    <h2 class="display-5 fw-bold text-primary">
                        <i class="fas fa-redo me-2"></i>Detection des Absences Recurrentes
                    </h2>
                    <p class="text-muted">Système de cycles infinis d'avertissements et convocations</p>
                    <div class="alert alert-info">
                        <i class="fas fa-envelope me-2"></i>
                        <strong>Tous les emails sont envoyés depuis : paramedicalecne@gmail.com</strong>
                    </div>
                </div>

                <!-- Container pour les messages -->
                <div id="message-container"></div>
                
                <!-- Navigation -->
                <div class="card mb-4">
                    <div class="card-body text-center">
                        <div class="btn-group" role="group">
                            <a href="gerer_absences.php" class="btn btn-outline-primary nav-btn">
                                <i class="fas fa-clipboard-check me-2"></i>Gérer les Absences
                            </a>
                            <a href="suivi_absences.php" class="btn btn-outline-primary nav-btn">
                                <i class="fas fa-chart-line me-2"></i>Suivi des Absences
                            </a>
                            <a href="mise_en_demeure.php" class="btn btn-outline-warning nav-btn">
                                <i class="fas fa-exclamation-triangle me-2"></i>Mise en Demeure
                            </a>
                            <a href="radiation.php" class="btn btn-outline-danger nav-btn">
                                <i class="fas fa-user-slash me-2"></i>Radiation
                            </a>
                            <a href="conseil_discipline.php" class="btn btn-outline-dark nav-btn">
                                <i class="fas fa-gavel me-2"></i>Conseil de Discipline
                            </a>
                            <a href="absences_justifier.php" class="btn btn-outline-info nav-btn">
                                <i class="fas fa-check-circle me-2"></i>Absences à Justifier
                            </a>
                            <a href="consulter_justifications.php" class="btn btn-outline-success nav-btn">
                                <i class="fas fa-file-alt me-2"></i>Consulter Justifications
                            </a>
                            <a href="absences_recurrentes.php" class="btn btn-warning nav-btn active">
                                <i class="fas fa-redo me-2"></i>Absences Recurrentes
                                <?php if($total_etudiants > 0 && !$show_consultation): ?>
                                <span class="badge bg-danger auto-refresh-badge"><?php echo $total_etudiants; ?></span>
                                <?php endif; ?>
                            </a>
                            <a href="statistiques.php" class="btn btn-outline-success nav-btn">Statistiques</a>
                        </div>
                    </div>
                </div>

                <!-- Onglets pour basculer entre détection et consultation -->
                <div class="card mb-4">
                    <div class="card-header bg-primary text-white">
                        <ul class="nav nav-tabs card-header-tabs">
                            <li class="nav-item">
                                <a class="nav-link <?php echo !$show_consultation ? 'active text-dark' : 'text-white'; ?>" 
                                   href="?consultation=false">
                                    <i class="fas fa-robot me-2"></i>Detection Automatique
                                </a>
                            </li>
                            <li class="nav-item">
                                <a class="nav-link <?php echo $show_consultation ? 'active text-dark' : 'text-white'; ?>" 
                                   href="?consultation=true">
                                    <i class="fas fa-search me-2"></i>Consulter Avertissements
                                </a>
                            </li>
                        </ul>
                    </div>
                    
                    <div class="card-body">
                        <?php if(!$show_consultation): ?>
                        <!-- CONTENU DETECTION AUTOMATIQUE -->
                        
                        <!-- Filtres par date -->
                        <div class="card mb-4">
                            <div class="card-header bg-primary text-white">
                                <h5 class="mb-0"><i class="fas fa-filter me-2"></i>Filtre par période</h5>
                            </div>
                            <div class="card-body">
                                <form method="POST" class="row g-3">
                                    <div class="col-md-5">
                                        <label for="date_du" class="form-label">Du</label>
                                        <input type="date" class="form-control" id="date_du" name="date_du" value="<?php echo $date_du; ?>" required>
                                    </div>
                                    <div class="col-md-5">
                                        <label for="date_au" class="form-label">Au</label>
                                        <input type="date" class="form-control" id="date_au" name="date_au" value="<?php echo $date_au; ?>" required>
                                    </div>
                                    <div class="col-md-2 d-flex align-items-end">
                                        <button type="submit" class="btn btn-primary w-100">
                                            <i class="fas fa-filter me-2"></i>Filtrer
                                        </button>
                                    </div>
                                </form>
                                <div class="mt-3">
                                    <small class="text-muted">
                                        <i class="fas fa-info-circle me-1"></i>
                                        Période sélectionnée : du <?php echo date('d/m/Y', strtotime($date_du)); ?> au <?php echo date('d/m/Y', strtotime($date_au)); ?>
                                    </small>
                                </div>
                            </div>
                        </div>

                        <!-- En-tête avec informations automatiques -->
                        <div class="card mb-4">
                            <div class="card-header bg-warning text-dark">
                                <h5 class="mb-0">
                                    <i class="fas fa-robot me-2"></i>
                                    Detection Automatique Active
                                    <span class="badge bg-success float-end">
                                        <i class="fas fa-sync-alt me-1"></i> Temps réel
                                    </span>
                                </h5>
                            </div>
                            <div class="card-body">
                                <div class="row text-center">
                                    <div class="col-md-3">
                                        <h3 class="text-warning"><?php echo $total_etudiants; ?></h3>
                                        <p class="mb-0">Étudiants détectés</p>
                                    </div>
                                    <div class="col-md-3">
                                        <h3 class="text-primary"><?php echo $total_patterns; ?></h3>
                                        <p class="mb-0">Patterns d'absence</p>
                                    </div>
                                    <div class="col-md-3">
                                        <h3 class="text-info"><?php echo $moyenne_absences; ?></h3>
                                        <p class="mb-0">Moyenne d'absences/étudiant</p>
                                    </div>
                                    <div class="col-md-3">
                                        <h3 class="text-danger"><?php echo $count_danger; ?></h3>
                                        <p class="mb-0">Cas critiques</p>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="row">
                            <div class="col-md-3">
                                <!-- Filtres rapides -->
                                <div class="card stats-card mb-4">
                                    <div class="card-header bg-primary text-white">
                                        <h6 class="mb-0"><i class="fas fa-filter me-2"></i>Filtres Rapides</h6>
                                    </div>
                                    <div class="card-body">
                                        <div class="d-grid gap-2">
                                            <button class="btn btn-outline-danger btn-sm" onclick="filterByLevel('danger')">
                                                <i class="fas fa-exclamation-circle me-1"></i> Critiques (<?php echo $count_danger; ?>)
                                            </button>
                                            <button class="btn btn-outline-warning btn-sm" onclick="filterByLevel('warning')">
                                                <i class="fas fa-exclamation-triangle me-1"></i> Élevés (<?php echo $count_warning; ?>)
                                            </button>
                                            <button class="btn btn-outline-info btn-sm" onclick="filterByLevel('info')">
                                                <i class="fas fa-info-circle me-1"></i> Modérés (<?php echo $count_info; ?>)
                                            </button>
                                            <button class="btn btn-outline-secondary btn-sm" onclick="clearFilter()">
                                                <i class="fas fa-eye me-1"></i> Tout voir
                                            </button>
                                        </div>
                                    </div>
                                </div>

                                <!-- Statistiques détaillées -->
                                <div class="card stats-card mb-4">
                                    <div class="card-header bg-success text-white">
                                        <h6 class="mb-0"><i class="fas fa-chart-pie me-2"></i>Repartition</h6>
                                    </div>
                                    <div class="card-body">
                                        <div class="mb-3">
                                            <small class="text-muted">Niveaux d'alerte:</small>
                                            <div class="progress mt-1">
                                                <div class="progress-bar bg-danger" style="width: <?php echo $total_etudiants > 0 ? ($count_danger/$total_etudiants)*100 : 0; ?>%"></div>
                                                <div class="progress-bar bg-warning" style="width: <?php echo $total_etudiants > 0 ? ($count_warning/$total_etudiants)*100 : 0; ?>%"></div>
                                                <div class="progress-bar bg-info" style="width: <?php echo $total_etudiants > 0 ? ($count_info/$total_etudiants)*100 : 0; ?>%"></div>
                                            </div>
                                        </div>
                                        
                                        <div class="mt-3">
                                            <small class="text-muted">Jours les plus concernés:</small>
                                            <?php
                                            $jours_count = [];
                                            foreach($absences_recurrentes_filtrees as $absence) {
                                                $jour = $absence['jour_semaine'];
                                                $jours_count[$jour] = isset($jours_count[$jour]) ? $jours_count[$jour] + 1 : 1;
                                            }
                                            arsort($jours_count);
                                            ?>
                                            <?php foreach(array_slice($jours_count, 0, 3) as $jour => $count): ?>
                                            <div class="mt-1">
                                                <small>
                                                    <i class="fas fa-calendar-day me-1 text-primary"></i>
                                                    <?php echo traduireJour($jour); ?>: 
                                                    <span class="badge bg-secondary"><?php echo $count; ?></span>
                                                </small>
                                            </div>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                </div>

                                <!-- Légende -->
                                <div class="card stats-card">
                                    <div class="card-header bg-secondary text-white">
                                        <h6 class="mb-0"><i class="fas fa-info-circle me-2"></i>Légende</h6>
                                    </div>
                                    <div class="card-body">
                                        <div class="mb-2">
                                            <span class="badge bg-danger me-1">4+</span>
                                            <small>Convocation (compteur réinitialisé)</small>
                                        </div>
                                        <div class="mb-2">
                                            <span class="badge bg-warning me-1">3</span>
                                            <small>Avertissement (étudiant peut réapparaître)</small>
                                        </div>
                                        <div class="mb-2">
                                            <span class="badge bg-info me-1">2</span>
                                            <small>Surveillance</small>
                                        </div>
                                        <hr>
                                        <div class="mb-2">
                                            <span class="pattern-indicator pattern-hebdomadaire"></span>
                                            <small>Recurrence hebdomadaire</small>
                                        </div>
                                        <div class="mb-2">
                                            <span class="pattern-indicator pattern-bi-hebdomadaire"></span>
                                            <small>Recurrence bi-hebdomadaire</small>
                                        </div>
                                        <div class="mb-2">
                                            <span class="pattern-indicator pattern-mensuelle"></span>
                                            <small>Recurrence mensuelle</small>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="col-md-9">
                                <!-- Liste des absences récurrentes -->
                                <div class="card">
                                    <div class="card-header bg-warning text-dark">
                                        <h5 class="mb-0">
                                            <i class="fas fa-list me-2"></i>
                                            Liste des Absences Recurrentes Detectees
                                            <?php if($total_etudiants > 0): ?>
                                            <span class="badge bg-danger float-end"><?php echo $total_etudiants; ?> etudiant(s)</span>
                                            <?php endif; ?>
                                        </h5>
                                    </div>
                                    <div class="card-body">
                                        <?php if(!empty($absences_recurrentes_filtrees)): ?>
                                            <div class="alert alert-info">
                                                <i class="fas fa-robot me-2"></i>
                                                <strong>Système amélioré de cycles par motif</strong> - 
                                                Chaque motif (jour + période) a son propre cycle indépendant.
                                                Exemple: "Mardi matin" et "Mercredi après-midi" sont traités séparément.
                                                Dernière mise à jour: <?php echo date('d/m/Y à H:i'); ?>
                                            </div>
                                            
                                            <?php foreach($absences_recurrentes_filtrees as $index => $absence): ?>
                                            <?php 
                                            // Compter les absences NON TRAITÉES pour ce motif spécifique
                                            $nb_absences_non_traitees = compterAbsencesNonTraitees($db, $absence['id'], $absence['jour_semaine'], $absence['periode_nom']);
                                            
                                            $niveau_alerte = getNiveauAlerte($nb_absences_non_traitees, $absence['ecart_jours']);
                                            $frequence = calculerFrequence($absence['premiere_absence'], $absence['derniere_absence'], $absence['nb_absences_total']);
                                            $regularite = calculerRegularite($absence['nb_absences_total'], $absence['ecart_jours']);
                                            $initiales = substr($absence['prenom'], 0, 1) . substr($absence['nom'], 0, 1);
                                            
                                            // Vérifier le cycle actuel pour ce motif spécifique
                                            $cycle_actuel = getCycleActuel($db, $absence['id'], $absence['jour_semaine'], $absence['periode_nom']);
                                            $cycle_actuel = $cycle_actuel > 0 ? $cycle_actuel : 1;
                                            
                                            // Vérifier le DERNIER avertissement envoyé pour ce motif
                                            $dernier_avertissement = getDernierAvertissementEnvoye($db, $absence['id'], $absence['jour_semaine'], $absence['periode_nom']);
                                            $dernier_type = $dernier_avertissement ? $dernier_avertissement['type'] : null;
                                            $dernier_cycle = $dernier_avertissement ? $dernier_avertissement['cycle'] : 0;
                                            
                                            // Déterminer quel bouton afficher - LOGIQUE AMÉLIORÉE
                                            $afficher_avertissement = false;
                                            $afficher_convocation = false;
                                            $afficher_surveillance = false;
                                            
                                            // Si 4+ absences non traitées → Bouton CONVOCATION
                                            if ($nb_absences_non_traitees >= 4) {
                                                // Vérifier si une convocation a déjà été envoyée dans ce cycle pour ce motif
                                                if ($dernier_type !== 'convocation_absence_recurrente' || $dernier_cycle < $cycle_actuel) {
                                                    $afficher_convocation = true;
                                                }
                                            } 
                                            // Si 3 absences non traitées → Bouton AVERTISSEMENT
                                            elseif ($nb_absences_non_traitees >= 3) {
                                                // Vérifier si un avertissement a déjà été envoyé dans ce cycle pour ce motif
                                                if ($dernier_type !== 'avertissement_absence_recurrente' || $dernier_cycle < $cycle_actuel) {
                                                    $afficher_avertissement = true;
                                                }
                                            } 
                                            // Si 2 absences non traitées → Bouton SURVEILLANCE
                                            elseif ($nb_absences_non_traitees == 2) {
                                                $afficher_surveillance = true;
                                            }
                                            ?>
                                            <div class="card alert-card mb-3 alert-<?php echo $niveau_alerte; ?>" data-niveau="<?php echo $niveau_alerte; ?>">
                                                <div class="card-body">
                                                    <div class="row align-items-center">
                                                        <div class="col-md-1 text-center">
                                                            <div class="student-avatar">
                                                                <?php echo strtoupper($initiales); ?>
                                                            </div>
                                                        </div>
                                                        <div class="col-md-6">
                                                            <h6 class="fw-bold mb-1">
                                                                <?php echo $absence['nom'] . ' ' . $absence['prenom']; ?>
                                                                <small class="text-muted">(<?php echo $absence['matricule']; ?>)</small>
                                                                <?php if($dernier_type == 'convocation_absence_recurrente'): ?>
                                                                <span class="badge bg-dark ms-2">
                                                                    <i class="fas fa-gavel me-1"></i>Cycle <?php echo $dernier_cycle; ?> terminé
                                                                </span>
                                                                <?php elseif($dernier_type == 'avertissement_absence_recurrente'): ?>
                                                                <span class="badge bg-warning ms-2">
                                                                    <i class="fas fa-envelope me-1"></i>Cycle <?php echo $dernier_cycle; ?> en cours
                                                                </span>
                                                                <?php else: ?>
                                                                <span class="badge bg-info ms-2">
                                                                    <i class="fas fa-play me-1"></i>Cycle <?php echo $cycle_actuel; ?>
                                                                </span>
                                                                <?php endif; ?>
                                                            </h6>
                                                            <div class="mb-2">
                                                                <span class="badge bg-<?php echo $niveau_alerte; ?> me-2">
                                                                    <?php echo $nb_absences_non_traitees; ?> absence(s) non traitées
                                                                </span>
                                                                <span class="badge bg-secondary me-2">
                                                                    <i class="fas fa-calendar-day me-1"></i>
                                                                    <?php echo traduireJour($absence['jour_semaine']); ?> <?php echo $absence['periode_nom']; ?>
                                                                </span>
                                                                <span class="badge bg-dark">
                                                                    <span class="pattern-indicator pattern-<?php echo strtolower(str_replace('-', '', $frequence)); ?>"></span>
                                                                    <?php echo $frequence; ?>
                                                                </span>
                                                            </div>
                                                            <div class="mb-2">
                                                                <small class="text-muted">
                                                                    <strong>Specialite:</strong> <?php echo $absence['specialite_nom']; ?> - 
                                                                    <strong>Annee:</strong> <?php echo $absence['annee_nom']; ?>
                                                                </small>
                                                            </div>
                                                            <p class="mb-1">
                                                                <strong>Dates d'absence (total):</strong> 
                                                                <span class="text-muted"><?php echo $absence['dates_absences']; ?></span>
                                                            </p>
                                                            <div class="d-flex justify-content-between align-items-center">
                                                                <small class="text-muted">
                                                                    Période: du <?php echo date('d/m/Y', strtotime($absence['premiere_absence'])); ?> 
                                                                    au <?php echo date('d/m/Y', strtotime($absence['derniere_absence'])); ?>
                                                                    (<?php echo $absence['ecart_jours']; ?> jours)
                                                                </small>
                                                                <small class="text-muted">
                                                                    <strong>Regularite:</strong> <?php echo $regularite; ?>%
                                                                </small>
                                                            </div>
                                                        </div>
                                                        <div class="col-md-5 text-end">
                                                            <div class="btn-group-vertical">
                                                                <?php if($afficher_convocation): ?>
                                                                <button type="button" 
                                                                        class="btn btn-convocation btn-sm mb-2" 
                                                                        onclick="envoyerConvocation(<?php echo $absence['id']; ?>, '<?php echo addslashes($absence['nom'] . ' ' . $absence['prenom']); ?>', '<?php echo $absence['jour_semaine']; ?>', '<?php echo $absence['periode_nom']; ?>', <?php echo $cycle_actuel; ?>)">
                                                                    <i class="fas fa-gavel me-1"></i> Envoyer Convocation
                                                                    <br><small>Cycle <?php echo $cycle_actuel; ?> - Compteur réinitialisé</small>
                                                                </button>
                                                                <?php elseif($afficher_avertissement): ?>
                                                                <button type="button" 
                                                                        class="btn btn-avertissement btn-sm mb-2" 
                                                                        onclick="envoyerAvertissement(<?php echo $absence['id']; ?>, '<?php echo addslashes($absence['nom'] . ' ' . $absence['prenom']); ?>', '<?php echo $absence['jour_semaine']; ?>', '<?php echo $absence['periode_nom']; ?>', <?php echo $cycle_actuel; ?>)">
                                                                    <i class="fas fa-envelope me-1"></i> Envoyer Avertissement
                                                                    <br><small>Cycle <?php echo $cycle_actuel; ?> - Peut réapparaître pour convocation</small>
                                                                </button>
                                                                <?php elseif($afficher_surveillance): ?>
                                                                <button type="button" 
                                                                        class="btn btn-surveillance btn-sm mb-2" 
                                                                        onclick="surveillerEtudiant(<?php echo $absence['id']; ?>, '<?php echo addslashes($absence['nom'] . ' ' . $absence['prenom']); ?>')">
                                                                    <i class="fas fa-eye me-1"></i> Surveiller
                                                                    <br><small>Cycle <?php echo $cycle_actuel; ?> - Pattern détecté</small>
                                                                </button>
                                                                <?php endif; ?>
                                                                
                                                                <a href="suivi_absences.php?etudiant_id=<?php echo $absence['id']; ?>" 
                                                                   class="btn btn-outline-primary btn-sm mb-1">
                                                                    <i class="fas fa-chart-line me-1"></i> Voir le suivi
                                                                </a>
                                                                <a href="mise_en_demeure.php?etudiant_id=<?php echo $absence['id']; ?>" 
                                                                   class="btn btn-outline-warning btn-sm mb-1">
                                                                    <i class="fas fa-exclamation-triangle me-1"></i> Mise en demeure
                                                                </a>
                                                                <a href="consulter_justifications.php?etudiant_id=<?php echo $absence['id']; ?>" 
                                                                   class="btn btn-outline-info btn-sm">
                                                                    <i class="fas fa-file-alt me-1"></i> Voir justifications
                                                                </a>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                            <?php endforeach; ?>
                                            
                                            <!-- Boutons d'action -->
                                            <div class="mt-4 text-center">
                                                <button class="btn btn-success me-2" onclick="exporterExcel()">
                                                    <i class="fas fa-file-excel me-2"></i> Exporter la liste
                                                </button>
                                                <button class="btn btn-primary" onclick="actualiserPage()">
                                                    <i class="fas fa-sync-alt me-2"></i> Actualiser
                                                </button>
                                            </div>
                                            
                                        <?php else: ?>
                                            <div class="text-center py-5">
                                                <i class="fas fa-check-circle fa-3x text-success mb-3"></i>
                                                <h5>Aucune absence recurrente detectee</h5>
                                                <p class="text-muted">
                                                    Aucun pattern d'absence recurrent n'a été trouvé dans le système pour la période sélectionnée.
                                                </p>
                                                <div class="alert alert-info mt-3">
                                                    <i class="fas fa-lightbulb me-2"></i>
                                                    <strong>Le système surveille en permanence</strong> - 
                                                    Dès qu'un étudiant aura au moins 2 absences le même jour et même période, il apparaîtra ici automatiquement.
                                                </div>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                        
                        <?php else: ?>
                        <!-- CONTENU CONSULTATION DES AVERTISSEMENTS -->
                        
                        <?php
                        // Récupérer tous les avertissements et convocations
                        $query_avertissements = "
                            SELECT 
                                ea.*,
                                e.matricule,
                                e.nom,
                                e.prenom,
                                e.email,
                                s.nom as specialite_nom,
                                an.nom as annee_nom
                            FROM envois_avertissement ea
                            JOIN etudiants e ON ea.etudiant_id = e.id
                            LEFT JOIN specialites s ON e.specialite_id = s.id
                            LEFT JOIN annees_etude an ON e.annee_etude_id = an.id
                            ORDER BY ea.date_envoi DESC, ea.cycle DESC
                        ";
                        
                        $stmt_avertissements = $db->prepare($query_avertissements);
                        $stmt_avertissements->execute();
                        $avertissements = $stmt_avertissements->fetchAll(PDO::FETCH_ASSOC);
                        ?>
                        
                        <div class="card">
                            <div class="card-header bg-info text-white">
                                <h5 class="mb-0">
                                    <i class="fas fa-history me-2"></i>
                                    Historique des Avertissements et Convocations
                                    <span class="badge bg-light text-info float-end"><?php echo count($avertissements); ?> envois</span>
                                </h5>
                            </div>
                            <div class="card-body">
                                <?php if(!empty($avertissements)): ?>
                                    <div class="table-responsive">
                                        <table class="table table-hover">
                                            <thead class="table-light">
                                                <tr>
                                                    <th>Date</th>
                                                    <th>Étudiant</th>
                                                    <th>Type</th>
                                                    <th>Cycle</th>
                                                    <th>Motif</th>
                                                    <th>Specialite</th>
                                                    <th>Annee</th>
                                                    <th>Actions</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php foreach($avertissements as $avert): 
                                                    $jour_traduit = traduireJour($avert['jour_semaine']);
                                                ?>
                                                <tr>
                                                    <td>
                                                        <?php echo date('d/m/Y H:i', strtotime($avert['date_envoi'])); ?>
                                                    </td>
                                                    <td>
                                                        <strong><?php echo $avert['prenom'] . ' ' . $avert['nom']; ?></strong>
                                                        <br><small class="text-muted"><?php echo $avert['matricule']; ?></small>
                                                    </td>
                                                    <td>
                                                        <?php if($avert['type'] == 'convocation_absence_recurrente'): ?>
                                                        <span class="badge bg-danger">
                                                            <i class="fas fa-gavel me-1"></i> Convocation
                                                        </span>
                                                        <?php else: ?>
                                                        <span class="badge bg-warning">
                                                            <i class="fas fa-envelope me-1"></i> Avertissement
                                                        </span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td>
                                                        <span class="badge bg-primary">Cycle <?php echo isset($avert['cycle']) ? $avert['cycle'] : 1; ?></span>
                                                    </td>
                                                    <td>
                                                        <?php if(!empty($avert['jour_semaine']) && !empty($avert['periode_nom'])): ?>
                                                        <small><?php echo $jour_traduit; ?> <?php echo $avert['periode_nom']; ?></small>
                                                        <?php else: ?>
                                                        <small class="text-muted">Non spécifié</small>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td><?php echo $avert['specialite_nom']; ?></td>
                                                    <td><?php echo $avert['annee_nom']; ?></td>
                                                    <td>
                                                        <a href="suivi_absences.php?etudiant_id=<?php echo $avert['etudiant_id']; ?>" 
                                                           class="btn btn-sm btn-outline-primary">
                                                            <i class="fas fa-eye"></i>
                                                        </a>
                                                    </td>
                                                </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                    
                                    <!-- Statistiques de consultation -->
                                    <div class="row mt-4">
                                        <div class="col-md-3">
                                            <div class="card text-center">
                                                <div class="card-body">
                                                    <h3 class="text-warning">
                                                        <?php echo count(array_filter($avertissements, function($a) { return $a['type'] == 'avertissement_absence_recurrente'; })); ?>
                                                    </h3>
                                                    <p class="mb-0">Avertissements</p>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="col-md-3">
                                            <div class="card text-center">
                                                <div class="card-body">
                                                    <h3 class="text-danger">
                                                        <?php echo count(array_filter($avertissements, function($a) { return $a['type'] == 'convocation_absence_recurrente'; })); ?>
                                                    </h3>
                                                    <p class="mb-0">Convocations</p>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="col-md-3">
                                            <div class="card text-center">
                                                <div class="card-body">
                                                    <h3 class="text-primary">
                                                        <?php 
                                                        $cycles = array_unique(array_column($avertissements, 'cycle'));
                                                        echo count($cycles);
                                                        ?>
                                                    </h3>
                                                    <p class="mb-0">Cycles differents</p>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="col-md-3">
                                            <div class="card text-center">
                                                <div class="card-body">
                                                    <h3 class="text-success">
                                                        <?php 
                                                        $etudiants = array_unique(array_column($avertissements, 'etudiant_id'));
                                                        echo count($etudiants);
                                                        ?>
                                                    </h3>
                                                    <p class="mb-0">Étudiants concernés</p>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    
                                <?php else: ?>
                                    <div class="text-center py-5">
                                        <i class="fas fa-inbox fa-3x text-muted mb-3"></i>
                                        <h5>Aucun avertissement envoyé</h5>
                                        <p class="text-muted">
                                            Aucun étudiant n'a reçu d'avertissement ou de convocation pour le moment.
                                        </p>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                        
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // Fonction pour envoyer avertissement
        function envoyerAvertissement(etudiantId, nomEtudiant, jourSemaine, periodeNom, cycle) {
            console.log('Envoi avertissement pour:', etudiantId, nomEtudiant, 'Cycle:', cycle, 'Motif:', jourSemaine, periodeNom);
            
            if (!confirm(`Voulez-vous envoyer un avertissement à ${nomEtudiant} ?\n\nCYCLE ${cycle} - ${jourSemaine} ${periodeNom}:\n- L'etudiant sera informe du risque de dispense de module\n- Le directeur (infspm25000@gmail.com) sera notifie\n- Email envoyé depuis : paramedicalecne@gmail.com\n- L'étudiant pourra réapparaître pour convocation à la 4ème absence`)) {
                return;
            }
            
            // Afficher un indicateur de chargement
            const messageContainer = document.getElementById('message-container');
            const loadingDiv = document.createElement('div');
            loadingDiv.className = 'alert alert-info alert-dismissible fade show';
            loadingDiv.innerHTML = `
                <i class="fas fa-spinner fa-spin me-2"></i>
                Envoi de l'avertissement Cycle ${cycle} (${jourSemaine} ${periodeNom}) en cours...
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            `;
            messageContainer.appendChild(loadingDiv);
            
            const formData = new FormData();
            formData.append('action', 'envoyer_avertissement_recurrent');
            formData.append('etudiant_id', etudiantId);
            formData.append('jour_semaine', jourSemaine);
            formData.append('periode_nom', periodeNom);
            
            fetch('absences_recurrentes.php', {
                method: 'POST',
                body: formData
            })
            .then(response => {
                if (!response.ok) {
                    throw new Error('Erreur HTTP: ' + response.status);
                }
                return response.json();
            })
            .then(data => {
                // Supprimer le message de chargement
                loadingDiv.remove();
                
                // Afficher le résultat
                afficherMessage(data.message, data.success ? 'success' : 'danger');
                
                // Actualiser la page après 2 secondes
                if (data.success) {
                    setTimeout(() => {
                        window.location.reload();
                    }, 2000);
                }
            })
            .catch(error => {
                console.error('Erreur:', error);
                loadingDiv.remove();
                afficherMessage('Erreur de connexion au serveur: ' + error.message, 'danger');
            });
        }

        // Fonction pour envoyer convocation
        function envoyerConvocation(etudiantId, nomEtudiant, jourSemaine, periodeNom, cycle) {
            console.log('Envoi convocation pour:', etudiantId, nomEtudiant, 'Cycle:', cycle, 'Motif:', jourSemaine, periodeNom);
            
            if (!confirm(`Voulez-vous envoyer une convocation à ${nomEtudiant} ?\n\nCYCLE ${cycle} - ${jourSemaine} ${periodeNom}:\n- L'etudiant recevra une convocation officielle\n- Le directeur (infspm25000@gmail.com) sera informé\n- Email envoyé depuis : paramedicalecne@gmail.com\n- LE COMPTEUR SERA RÉINITIALISÉ À 0 pour ce motif\n- L'étudiant pourra démarrer un nouveau cycle`)) {
                return;
            }
            
            // Afficher un indicateur de chargement
            const messageContainer = document.getElementById('message-container');
            const loadingDiv = document.createElement('div');
            loadingDiv.className = 'alert alert-info alert-dismissible fade show';
            loadingDiv.innerHTML = `
                <i class="fas fa-spinner fa-spin me-2"></i>
                Envoi de la convocation Cycle ${cycle} (${jourSemaine} ${periodeNom}) en cours...
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            `;
            messageContainer.appendChild(loadingDiv);
            
            const formData = new FormData();
            formData.append('action', 'envoyer_convocation');
            formData.append('etudiant_id', etudiantId);
            formData.append('jour_semaine', jourSemaine);
            formData.append('periode_nom', periodeNom);
            
            fetch('absences_recurrentes.php', {
                method: 'POST',
                body: formData
            })
            .then(response => {
                if (!response.ok) {
                    throw new Error('Erreur HTTP: ' + response.status);
                }
                return response.json();
            })
            .then(data => {
                // Supprimer le message de chargement
                loadingDiv.remove();
                
                // Afficher le résultat
                afficherMessage(data.message, data.success ? 'success' : 'danger');
                
                // Actualiser la page après 2 secondes
                if (data.success) {
                    setTimeout(() => {
                        window.location.reload();
                    }, 2000);
                }
            })
            .catch(error => {
                console.error('Erreur:', error);
                loadingDiv.remove();
                afficherMessage('Erreur de connexion au serveur: ' + error.message, 'danger');
            });
        }

        // Fonction pour surveiller un étudiant (2 absences)
        function surveillerEtudiant(etudiantId, nomEtudiant) {
            afficherMessage(`🔍 L'etudiant ${nomEtudiant} est sous surveillance. Avertissement à 3 absences, convocation à 4 absences.`, 'info');
        }

        // Fonction pour afficher les messages
        function afficherMessage(message, type) {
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

        // Filtrage par niveau d'alerte
        function filterByLevel(niveau) {
            const cards = document.querySelectorAll('.alert-card');
            cards.forEach(card => {
                if (card.getAttribute('data-niveau') === niveau) {
                    card.style.display = 'block';
                } else {
                    card.style.display = 'none';
                }
            });
        }

        // Effacer le filtre
        function clearFilter() {
            const cards = document.querySelectorAll('.alert-card');
            cards.forEach(card => {
                card.style.display = 'block';
            });
        }

        // Actualiser la page
        function actualiserPage() {
            window.location.reload();
        }

        // Export Excel
        function exporterExcel() {
            const tableau = document.createElement('table');
            
            // En-têtes
            const ligneEntete = tableau.insertRow();
            const entetes = ['Matricule', 'Nom', 'Prenom', 'Specialite', 'Annee', 'Jour', 'Periode', 'Nb Absences (3 mois)', 'Dates', 'Frequence', 'Regularite', 'Niveau Alerte', 'Cycle'];
            entetes.forEach(entete => {
                const cellule = ligneEntete.insertCell();
                cellule.textContent = entete;
                cellule.style.fontWeight = 'bold';
                cellule.style.backgroundColor = '#f8f9fa';
            });
            
            // Données
            <?php foreach($absences_recurrentes_filtrees as $index => $absence): ?>
            <?php 
            $nb_absences_non_traitees = compterAbsencesNonTraitees($db, $absence['id'], $absence['jour_semaine'], $absence['periode_nom']);
            $frequence = calculerFrequence($absence['premiere_absence'], $absence['derniere_absence'], $absence['nb_absences_total']);
            $regularite = calculerRegularite($absence['nb_absences_total'], $absence['ecart_jours']);
            $niveau_alerte = getNiveauAlerte($nb_absences_non_traitees, $absence['ecart_jours']);
            $cycle_actuel = getCycleActuel($db, $absence['id'], $absence['jour_semaine'], $absence['periode_nom']);
            $cycle_actuel = $cycle_actuel > 0 ? $cycle_actuel : 1;
            ?>
            let ligneDonnees<?php echo $index; ?> = tableau.insertRow();
            ligneDonnees<?php echo $index; ?>.insertCell().textContent = '<?php echo $absence["matricule"]; ?>';
            ligneDonnees<?php echo $index; ?>.insertCell().textContent = '<?php echo $absence["nom"]; ?>';
            ligneDonnees<?php echo $index; ?>.insertCell().textContent = '<?php echo $absence["prenom"]; ?>';
            ligneDonnees<?php echo $index; ?>.insertCell().textContent = '<?php echo $absence["specialite_nom"]; ?>';
            ligneDonnees<?php echo $index; ?>.insertCell().textContent = '<?php echo $absence["annee_nom"]; ?>';
            ligneDonnees<?php echo $index; ?>.insertCell().textContent = '<?php echo traduireJour($absence["jour_semaine"]); ?>';
            ligneDonnees<?php echo $index; ?>.insertCell().textContent = '<?php echo $absence["periode_nom"]; ?>';
            ligneDonnees<?php echo $index; ?>.insertCell().textContent = '<?php echo $nb_absences_non_traitees; ?>';
            ligneDonnees<?php echo $index; ?>.insertCell().textContent = '<?php echo $absence["dates_absences"]; ?>';
            ligneDonnees<?php echo $index; ?>.insertCell().textContent = '<?php echo $frequence; ?>';
            ligneDonnees<?php echo $index; ?>.insertCell().textContent = '<?php echo $regularite; ?>%';
            ligneDonnees<?php echo $index; ?>.insertCell().textContent = '<?php echo ucfirst($niveau_alerte); ?>';
            ligneDonnees<?php echo $index; ?>.insertCell().textContent = '<?php echo $cycle_actuel; ?>';
            <?php endforeach; ?>
            
            const html = tableau.outerHTML;
            const url = 'data:application/vnd.ms-excel;charset=utf-8,' + encodeURIComponent(html);
            const lien = document.createElement('a');
            lien.download = 'absences_recurrentes_<?php echo date('Y-m-d_H-i'); ?>.xls';
            lien.href = url;
            lien.click();
        }

        // Actualisation automatique toutes les 5 minutes
        setTimeout(() => {
            actualiserPage();
        }, 300000);
    </script>
</body>
</html>