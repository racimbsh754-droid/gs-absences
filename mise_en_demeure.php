<?php
session_start();
require_once "config/database.php";

$database = new Database();
$db = $database->getConnection();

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
        
    }
} catch (Exception $e) {
    error_log("Configuration SMTP: " . $e->getMessage());
    $smtp_config_ready = false;
}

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

// Fonction pour vérifier et créer/mettre à jour la table mises_en_demeure
function ensureMiseEnDemeureTableExists($db) {
    try {
        // Vérifier si la table existe
        $query = "SHOW TABLES LIKE 'mises_en_demeure'";
        $stmt = $db->query($query);
        $table_exists = $stmt->fetch();
        
        if (!$table_exists) {
            // Créer la table complète
            $query_create_table = "
                CREATE TABLE mises_en_demeure (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    etudiant_id INT NOT NULL,
                    numero_mise INT NOT NULL DEFAULT 1,
                    date_envoi DATETIME NOT NULL,
                    motif TEXT,
                    statut ENUM('en_attente', 'envoyee', 'traitee') DEFAULT 'en_attente',
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (etudiant_id) REFERENCES etudiants(id)
                )
            ";
            $db->exec($query_create_table);
            error_log("Table mises_en_demeure créée avec succès");
            return true;
        } else {
            // Vérifier et ajouter les colonnes manquantes
            $columns_to_check = ['motif', 'statut', 'created_at'];
            
            foreach ($columns_to_check as $column_name) {
                try {
                    // Vérifier si la colonne existe
                    $check_column = "SHOW COLUMNS FROM mises_en_demeure LIKE '$column_name'";
                    $stmt_check = $db->query($check_column);
                    $column_exists = $stmt_check->fetch();
                    
                    if (!$column_exists) {
                        // Ajouter la colonne manquante
                        switch ($column_name) {
                            case 'motif':
                                $alter_query = "ALTER TABLE mises_en_demeure ADD COLUMN motif TEXT AFTER date_envoi";
                                break;
                            case 'statut':
                                $alter_query = "ALTER TABLE mises_en_demeure ADD COLUMN statut ENUM('en_attente', 'envoyee', 'traitee') DEFAULT 'en_attente' AFTER motif";
                                break;
                            case 'created_at':
                                $alter_query = "ALTER TABLE mises_en_demeure ADD COLUMN created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP AFTER statut";
                                break;
                            default:
                                continue 2;
                        }
                        
                        $db->exec($alter_query);
                        error_log("Colonne '$column_name' ajoutée à la table mises_en_demeure");
                    }
                } catch (Exception $e) {
                    error_log("Erreur lors de la vérification/ajout de la colonne '$column_name': " . $e->getMessage());
                }
            }
            return true;
        }
    } catch (Exception $e) {
        error_log("Erreur création/mise à jour table mises_en_demeure: " . $e->getMessage());
        return false;
    }
}

// Créer/mettre à jour la table au début
ensureMiseEnDemeureTableExists($db);

// Fonction pour vérifier si un jour est un jour d'étude (dimanche à jeudi)
function estJourEtude($date) {
    $jour_semaine = date('N', strtotime($date)); // 1=lundi, 7=dimanche
    // Les jours d'étude sont: dimanche(7), lundi(1), mardi(2), mercredi(3), jeudi(4)
    return $jour_semaine == 7 || ($jour_semaine >= 1 && $jour_semaine <= 4);
}

// Fonction pour obtenir le prochain jour d'étude
function getProchainJourEtude($date) {
    $date_temp = date('Y-m-d', strtotime($date . ' +1 day'));
    
    // Trouver le prochain jour d'étude (sauter vendredi/samedi)
    while (!estJourEtude($date_temp)) {
        $date_temp = date('Y-m-d', strtotime($date_temp . ' +1 day'));
    }
    
    return $date_temp;
}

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

// FONCTION CORRIGÉE : Détecter les séquences de 3 jours d'étude consécutifs d'absence complète
function detecterSequencesAbsences($db, $etudiant_id) {
    // Récupérer toutes les absences non justifiées des 60 derniers jours
    $query = "
        SELECT DISTINCT date_absence 
        FROM absences 
        WHERE etudiant_id = ? 
        AND est_justifie = 0
        AND date_absence >= DATE_SUB(CURDATE(), INTERVAL 60 DAY)
        ORDER BY date_absence ASC
    ";
    
    $stmt = $db->prepare($query);
    $stmt->execute([$etudiant_id]);
    $absences = $stmt->fetchAll(PDO::FETCH_COLUMN);
    
    if (empty($absences)) {
        return [];
    }
    
    // Filtrer uniquement les jours d'étude (dimanche à jeudi)
    $absences_jours_etude = array_filter($absences, function($date) {
        return estJourEtude($date);
    });
    
    if (empty($absences_jours_etude)) {
        return [];
    }
    
    // Trier les dates
    sort($absences_jours_etude);
    
    $sequences = [];
    $current_sequence = [];
    $dernier_jour_vu = null;
    
    foreach ($absences_jours_etude as $date) {
        if (empty($current_sequence)) {
            $current_sequence[] = $date;
            $dernier_jour_vu = $date;
        } else {
            // Vérifier si c'est le prochain jour d'étude consécutif
            $prochain_jour_attendu = getProchainJourEtude($dernier_jour_vu);
            
            if ($date == $prochain_jour_attendu) {
                // C'est consécutif
                $current_sequence[] = $date;
                $dernier_jour_vu = $date;
            } else {
                // C'est une rupture, on vérifie la séquence actuelle
                if (count($current_sequence) >= 3) {
                    $sequences[] = $current_sequence;
                }
                // Commencer une nouvelle séquence
                $current_sequence = [$date];
                $dernier_jour_vu = $date;
            }
        }
    }
    
    // Vérifier la dernière séquence
    if (count($current_sequence) >= 3) {
        $sequences[] = $current_sequence;
    }
    
    return $sequences;
}

// NOUVELLE FONCTION : Vérifier si l'étudiant s'est présenté après la dernière mise en demeure
function etudiantPresentApresDerniereMise($db, $etudiant_id) {
    // Récupérer la date de la dernière mise en demeure
    $query_derniere_mise = "
        SELECT MAX(date_envoi) as derniere_mise_date
        FROM mises_en_demeure 
        WHERE etudiant_id = ?
    ";
    
    $stmt = $db->prepare($query_derniere_mise);
    $stmt->execute([$etudiant_id]);
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$result || !$result['derniere_mise_date']) {
        return true; // Pas de mise en demeure précédente, donc considéré comme "présent"
    }
    
    $derniere_mise_date = $result['derniere_mise_date'];
    
    // Vérifier si l'étudiant a été présent après sa dernière mise en demeure
    $query_presence = "
        SELECT COUNT(*) as nb_presences 
        FROM absences 
        WHERE etudiant_id = ? 
        AND date_absence > ?
        AND est_justifie = 1
    ";
    
    $stmt_presence = $db->prepare($query_presence);
    $stmt_presence->execute([$etudiant_id, $derniere_mise_date]);
    $result_presence = $stmt_presence->fetch(PDO::FETCH_ASSOC);
    
    return $result_presence['nb_presences'] > 0;
}

// FONCTION CORRIGÉE : Obtenir le numéro de mise (1, 2 ou 3) en tenant compte de la présence
function getNumeroMise($db, $etudiant_id) {
    // Vérifier si l'étudiant s'est présenté après sa dernière mise en demeure
    if (etudiantPresentApresDerniereMise($db, $etudiant_id)) {
        // Si présent, on repart à la 1ère mise
        return 1;
    }
    
    // Sinon, on continue avec le prochain numéro
    $query = "
        SELECT MAX(numero_mise) as dernier_numero 
        FROM mises_en_demeure 
        WHERE etudiant_id = ?
    ";
    
    $stmt = $db->prepare($query);
    $stmt->execute([$etudiant_id]);
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    
    $dernier_numero = $result['dernier_numero'] ? $result['dernier_numero'] : 0;
    
    // Ne pas dépasser 3 mises
    if ($dernier_numero >= 3) {
        return 3; // Déjà 3 mises, reste à 3 pour la radiation
    }
    
    return $dernier_numero + 1;
}

// Fonction pour vérifier si l'étudiant a déjà eu 3 mises en demeure
function aEu3Mises($db, $etudiant_id) {
    $query = "
        SELECT COUNT(*) as nb_mises 
        FROM mises_en_demeure 
        WHERE etudiant_id = ?
    ";
    
    $stmt = $db->prepare($query);
    $stmt->execute([$etudiant_id]);
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    
    return $result['nb_mises'] >= 3;
}

// Fonction pour vérifier si une mise en demeure a déjà été envoyée pour une séquence spécifique
function miseDejaEnvoyeePourSequence($db, $etudiant_id, $sequence_dates) {
    if (empty($sequence_dates)) {
        return false;
    }
    
    $date_debut = $sequence_dates[0];
    $date_fin = end($sequence_dates);
    
    // Vérifier si une mise en demeure a déjà été envoyée récemment pour ces dates
    $query = "
        SELECT COUNT(*) as deja_envoyee 
        FROM mises_en_demeure 
        WHERE etudiant_id = ? 
        AND date_envoi >= DATE_SUB(NOW(), INTERVAL 30 DAY)
        AND motif LIKE ?
    ";
    
    $motif_recherche = "%" . $date_debut . " à " . $date_fin . "%";
    $stmt = $db->prepare($query);
    $stmt->execute([$etudiant_id, $motif_recherche]);
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    
    return $result['deja_envoyee'] > 0;
}

// Fonction pour vérifier si une présence a rompu une séquence
function presenceRomptSequence($db, $etudiant_id, $sequence_dates) {
    if (empty($sequence_dates)) {
        return false;
    }
    
    $date_debut = $sequence_dates[0];
    $date_fin = end($sequence_dates);
    
    // Vérifier si l'étudiant a été présent pendant cette période
    $query = "
        SELECT COUNT(*) as nb_presences 
        FROM absences 
        WHERE etudiant_id = ? 
        AND date_absence >= ?
        AND date_absence <= ?
        AND est_justifie = 1
    ";
    
    $stmt = $db->prepare($query);
    $stmt->execute([$etudiant_id, $date_debut, $date_fin]);
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    
    return $result['nb_presences'] > 0;
}

// Fonction pour envoyer une mise en demeure par email
function envoyerMiseEnDemeure($etudiant, $numero_mise, $dates_absence, $config) {
    global $phpmailer_available;
    
    if (!$phpmailer_available) {
        error_log("PHPMailer n'est pas disponible");
        return false;
    }
    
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
        
        // Copie au directeur pour TOUTES les mises en demeure
        $mail->addCC($config['directeur_email']);
        
        // Contenu de l'email
        $mail->isHTML(true);
        $mail->Subject = "MISE EN DEMEURE N°$numero_mise - " . $etudiant['prenom'] . " " . $etudiant['nom'];
        
        // Préparer la liste des jours avec traduction
        $liste_jours = "";
        foreach($dates_absence as $date) {
            $jour_anglais = date('l', strtotime($date));
            $jour_francais = traduireJour($jour_anglais);
            $liste_jours .= "<li><strong>" . $jour_francais . " " . date('d/m/Y', strtotime($date)) . "</strong> - Jour complet d'absence</li>";
        }
        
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
                .danger { background: #ffebee; border: 1px solid #e74c3c; padding: 15px; margin: 15px 0; }
                .critical { background: #8b0000; color: white; border: 1px solid #8b0000; padding: 15px; margin: 15px 0; }
                .footer { background: #34495e; color: white; padding: 15px; text-align: center; }
                .dates-list { background: #f8f9fa; border: 1px solid #dee2e6; padding: 10px; margin: 10px 0; }
            </style>
        </head>
        <body>
            <div class='container'>
                <div class='header'>
                    <h2>Institut de Formation Paramédicale</h2>
                    <h3>MISE EN DEMEURE OFFICIELLE - N°$numero_mise</h3>
                </div>
                <div class='content'>
                    <p>Cher(e) <strong>{$etudiant['prenom']} {$etudiant['nom']}</strong>,</p>
                    
                    ";
        
        if ($numero_mise == 1) {
            $message .= "
                    <div class='warning'>
                        <h4 style='color: #e74c3c;'>⚠️ PREMIÈRE MISE EN DEMEURE</h4>
                        <p>Nous constatons que vous avez accumulé <strong>3 jours complets d'absences non justifiées consécutifs</strong> (jours d'étude uniquement).</p>
                    </div>
                    ";
        } elseif ($numero_mise == 2) {
            $message .= "
                    <div class='danger'>
                        <h4 style='color: #dc3545;'>🚨 DEUXIÈME MISE EN DEMEURE</h4>
                        <p>Vous avez accumulé à nouveau <strong>3 jours complets d'absences non justifiées consécutifs</strong> (jours d'étude uniquement).</p>
                    </div>
                    ";
        } else {
            $message .= "
                    <div class='critical'>
                        <h4 style='color: white;'>🚨🚨🚨 TROISIÈME MISE EN DEMEURE - DERNIER AVERTISSEMENT</h4>
                        <p>Vous avez accumulé à nouveau <strong>3 jours complets d'absences non justifiées consécutifs</strong> (jours d'étude uniquement).</p>
                        <p><strong>ATTENTION : C'est votre TROISIÈME mise en demeure. Toute nouvelle absence entraînera votre radiation définitive.</strong></p>
                    </div>
                    ";
        }
        
        $message .= "
                    
                    <p><strong>Détail de vos absences consécutives :</strong></p>
                    <div class='dates-list'>
                        <ul>
                            $liste_jours
                        </ul>
                    </div>
                    
                    <p><strong>Informations importantes :</strong></p>
                    <ul>
                        <li><strong>Numéro de mise en demeure :</strong> $numero_mise</li>
                        <li><strong>Matricule :</strong> {$etudiant['matricule']}</li>
                        <li><strong>Spécialité :</strong> {$etudiant['specialite_nom']}</li>
                        <li><strong>Année :</strong> {$etudiant['annee_nom']}</li>
                        <li><strong>Total d'absences :</strong> " . count($dates_absence) . " jours d'étude consécutifs</li>
                        <li><strong>Période :</strong> Du " . date('d/m/Y', strtotime($dates_absence[0])) . " au " . date('d/m/Y', strtotime(end($dates_absence))) . "</li>
                    </ul>
                    
                    <p><strong>Conséquences :</strong></p>
                    <ul>
        ";
        
        if ($numero_mise == 1) {
            $message .= "
                        <li>Ceci constitue votre <strong>première mise en demeure</strong></li>
                        <li>Vous êtes tenu(e) de vous présenter à tous les cours</li>
                        <li>Toute nouvelle séquence de 3 jours consécutifs d'absence entraînera une <strong>nouvelle mise en demeure</strong></li>
                        <li><strong>Si vous vous présentez</strong>, le compteur sera réinitialisé</li>
            ";
        } elseif ($numero_mise == 2) {
            $message .= "
                        <li>Ceci constitue votre <strong>deuxième mise en demeure</strong></li>
                        <li>Votre situation est devenue très préoccupante</li>
                        <li>Toute nouvelle séquence de 3 jours consécutifs d'absence entraînera une <strong>troisième mise en demeure</strong></li>
                        <li><strong>Si vous vous présentez</strong>, le compteur sera réinitialisé à la 1ère mise</li>
            ";
        } else {
            $message .= "
                        <li>Ceci constitue votre <strong>troisième mise en demeure</strong></li>
                        <li>Votre situation est extrêmement critique</li>
                        <li><strong>Toute nouvelle absence entraînera votre radiation définitive</strong></li>
                        <li><strong>Si vous vous présentez</strong>, vous éviterez la radiation immédiate</li>
            ";
        }
        
        $message .= "
                    </ul>
                    
                    <p><strong>À noter :</strong></p>
                    <p>Si vous vous présentez à au moins une séance (matin, après-midi, ou matin et après-midi), le compteur d'absences consécutives sera réinitialisé à 0 et la prochaine mise en demeure sera à nouveau la 1ère.</p>
                    
                    <p>Cordialement,<br>
                    <strong>La Direction</strong><br>
                    Institut de Formation Paramédicale</p>
                </div>
                <div class='footer'>
                    <p>Cet email est envoyé automatiquement. Merci de ne pas y répondre.</p>
                    <p>Copie envoyée au directeur : infspm25000@gmail.com</p>
                </div>
            </div>
        </body>
        </html>
        ";
        
        $mail->Body = $message;
        $mail->AltBody = strip_tags($message);
        
        if ($mail->send()) {
            error_log("Mise en demeure N°$numero_mise envoyée à: " . $etudiant['email'] . " et copie à: " . $config['directeur_email']);
            return true;
        } else {
            error_log("Erreur d'envoi de l'email: " . $mail->ErrorInfo);
            return false;
        }
        
    } catch (Exception $e) {
        error_log("Erreur exception envoi mise en demeure: " . $e->getMessage());
        return false;
    }
}

// Fonction pour enregistrer une mise en demeure
function enregistrerMiseEnDemeure($db, $etudiant_id, $numero_mise, $dates_sequence) {
    try {
        // Vérifier quelles colonnes existent
        $columns_exist = [];
        $columns_to_check = ['motif', 'statut'];
        
        foreach ($columns_to_check as $column) {
            try {
                $query_check = "SHOW COLUMNS FROM mises_en_demeure LIKE '$column'";
                $stmt_check = $db->query($query_check);
                $columns_exist[$column] = $stmt_check->fetch();
            } catch (Exception $e) {
                $columns_exist[$column] = false;
            }
        }
        
        // Construire la requête dynamiquement
        $columns = ['etudiant_id', 'numero_mise', 'date_envoi'];
        $placeholders = ['?', '?', 'NOW()'];
        $values = [$etudiant_id, $numero_mise];
        
        $date_debut = $dates_sequence[0];
        $date_fin = end($dates_sequence);
        $motif = "Mise en demeure N°$numero_mise pour 3 jours d'absences consécutives non justifiées (jours d'étude du $date_debut au $date_fin)";
        
        if ($columns_exist['motif']) {
            $columns[] = 'motif';
            $placeholders[] = '?';
            $values[] = $motif;
        }
        
        if ($columns_exist['statut']) {
            $columns[] = 'statut';
            $placeholders[] = "'envoyee'";
        }
        
        $columns_sql = implode(', ', $columns);
        $placeholders_sql = implode(', ', $placeholders);
        
        $query = "INSERT INTO mises_en_demeure ($columns_sql) VALUES ($placeholders_sql)";
        $stmt = $db->prepare($query);
        
        return $stmt->execute($values);
        
    } catch (Exception $e) {
        // Fallback : requête minimale
        $query = "INSERT INTO mises_en_demeure (etudiant_id, numero_mise, date_envoi) 
                  VALUES (?, ?, NOW())";
        $stmt = $db->prepare($query);
        return $stmt->execute([$etudiant_id, $numero_mise]);
    }
}

// FONCTION CORRIGÉE : Récupérer les étudiants avec des séquences d'absence
function getEtudiantsAvecSequencesAbsences($db) {
    // D'abord, récupérer tous les étudiants non radiés
    $query = "
        SELECT DISTINCT e.id, e.matricule, e.nom, e.prenom, e.email, 
               e.specialite_id, e.annee_etude_id, e.est_radie,
               s.nom as specialite_nom, an.nom as annee_nom
        FROM etudiants e
        LEFT JOIN specialites s ON e.specialite_id = s.id
        LEFT JOIN annees_etude an ON e.annee_etude_id = an.id
        WHERE e.est_radie = 0
        ORDER BY e.nom, e.prenom
    ";
    
    $stmt = $db->prepare($query);
    $stmt->execute();
    $etudiants = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $resultats = [];
    
    foreach ($etudiants as $etudiant) {
        // Vérifier si l'étudiant a déjà eu 3 mises en demeure
        if (aEu3Mises($db, $etudiant['id'])) {
            continue; // Passer au suivant - déjà 3 mises, donc radiation pour toute nouvelle absence
        }
        
        // Détecter TOUTES les séquences d'absence
        $sequences = detecterSequencesAbsences($db, $etudiant['id']);
        
        if (!empty($sequences)) {
            // Pour chaque séquence, vérifier si elle mérite une mise en demeure
            foreach ($sequences as $sequence) {
                // Vérifier si une présence a rompu cette séquence
                if (!presenceRomptSequence($db, $etudiant['id'], $sequence)) {
                    // Vérifier si une mise en demeure a déjà été envoyée pour cette séquence
                    if (!miseDejaEnvoyeePourSequence($db, $etudiant['id'], $sequence)) {
                        // DÉTERMINER LE NUMÉRO DE MISE EN TENANT COMPTE DE LA PRÉSENCE
                        $numero_mise = getNumeroMise($db, $etudiant['id']);
                        
                        // IMPORTANT : Si c'est la 4ème mise ou plus, on passe à la radiation
                        if ($numero_mise > 3) {
                            continue; // Passer à la radiation
                        }
                        
                        $resultats[] = [
                            'etudiant' => $etudiant,
                            'jours_consecutifs' => count($sequence),
                            'dates_absence' => $sequence,
                            'numero_mise' => $numero_mise,
                            'date_debut' => $sequence[0],
                            'date_fin' => end($sequence)
                        ];
                        
                        // On s'arrête à la première séquence valide (on traite une par une)
                        break;
                    }
                }
            }
        }
    }
    
    return $resultats;
}

// TRAITEMENT AJAX - DOIT ÊTRE AVANT TOUT HTML
if (isset($_POST['action']) && $_POST['action'] == 'envoyer_mise_en_demeure') {
    // Désactiver l'affichage des erreurs pour ne pas polluer le JSON
    ini_set('display_errors', 0);
    error_reporting(0);
    
    header('Content-Type: application/json');
    
    try {
        $etudiant_id = $_POST['etudiant_id'] ?? null;
        $numero_mise = $_POST['numero_mise'] ?? null;
        
        if (!$etudiant_id || !$numero_mise) {
            throw new Exception('Données manquantes');
        }
        
        // Vérifier si l'étudiant a déjà eu 3 mises en demeure
        if (aEu3Mises($db, $etudiant_id)) {
            throw new Exception('❌ Cet étudiant a déjà reçu 3 mises en demeure. Toute nouvelle absence entraîne la radiation.');
        }
        
        // Récupérer les informations de l'étudiant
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
            throw new Exception('❌ Étudiant non trouvé');
        }
        
        // Vérifier si l'étudiant a un email
        if (empty($etudiant['email'])) {
            throw new Exception('❌ Email de l\'étudiant non renseigné');
        }
        
        // Détecter les séquences d'absence
        $sequences = detecterSequencesAbsences($db, $etudiant_id);
        
        if (empty($sequences)) {
            throw new Exception('❌ Aucune séquence de 3 jours consécutifs d\'absence (jours d\'étude) détectée.');
        }
        
        // Prendre la première séquence valide
        $sequence_valide = null;
        foreach ($sequences as $sequence) {
            if (!presenceRomptSequence($db, $etudiant_id, $sequence) && 
                !miseDejaEnvoyeePourSequence($db, $etudiant_id, $sequence)) {
                $sequence_valide = $sequence;
                break;
            }
        }
        
        if (!$sequence_valide) {
            throw new Exception('❌ Aucune séquence valide pour une mise en demeure (présence ou mise déjà envoyée).');
        }
        
        // Vérifier le numéro de mise (calculé dynamiquement en tenant compte de la présence)
        $numero_mise_calcule = getNumeroMise($db, $etudiant_id);
        
        if ($numero_mise != $numero_mise_calcule) {
            // Si l'étudiant s'est présenté, on doit utiliser la 1ère mise
            if (etudiantPresentApresDerniereMise($db, $etudiant_id)) {
                $numero_mise = 1; // Forcer la 1ère mise
            } else {
                throw new Exception("❌ Incohérence de numéro de mise. Attendu: N°$numero_mise_calcule");
            }
        }
        
        // Envoyer l'email de mise en demeure à l'étudiant (avec copie au directeur)
        $result_etudiant = envoyerMiseEnDemeure($etudiant, $numero_mise, 
            $sequence_valide, $config_email_institut);
        
        // Enregistrer la mise en demeure
        if ($result_etudiant) {
            enregistrerMiseEnDemeure($db, $etudiant_id, $numero_mise, $sequence_valide);
            
            $message = "✅ Mise en demeure N°$numero_mise envoyée à l'étudiant et copie transmise au directeur.";
            $message .= "\n📅 Période: Du " . date('d/m/Y', strtotime($sequence_valide[0])) . " au " . date('d/m/Y', strtotime(end($sequence_valide)));
            $message .= "\n📊 Jours: " . count($sequence_valide) . " jours d'étude consécutifs";
            
            // Message spécial pour la 3ème mise en demeure
            if ($numero_mise == 3) {
                $message .= "\n\n⚠️ ATTENTION : C'est la TROISIÈME mise en demeure. Toute nouvelle absence entraînera la radiation définitive.";
            }
            
            // Message spécial si c'est une réinitialisation
            if ($numero_mise == 1 && etudiantPresentApresDerniereMise($db, $etudiant_id)) {
                $message .= "\n\n🔄 Compteur réinitialisé (étudiant présent après dernière mise)";
            }
            
            echo json_encode([
                'success' => true,
                'message' => $message
            ]);
        } else {
            throw new Exception('❌ Erreur lors de l\'envoi de l\'email. Vérifiez la configuration SMTP.');
        }
        
    } catch (Exception $e) {
        echo json_encode([
            'success' => false,
            'message' => $e->getMessage()
        ]);
    }
    
    exit(); // IMPORTANT : arrêter l'exécution après le JSON
}

// Récupérer les données pour l'affichage
$etudiants_sequences = getEtudiantsAvecSequencesAbsences($db);

// Fonction pour récupérer les informations spécialité/année
function getInfoEtudiant($db, $specialite_id, $annee_etude_id) {
    $query = "SELECT s.nom as specialite, ae.nom as annee 
              FROM specialites s, annees_etude ae 
              WHERE s.id = ? AND ae.id = ?";
    $stmt = $db->prepare($query);
    $stmt->execute([$specialite_id, $annee_etude_id]);
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    return $result ? $result : ['specialite' => 'Non spécifié', 'annee' => 'Non spécifié'];
}
?>

<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mises en Demeure</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        :root {
            --primary-color: #2c3e50;
            --secondary-color: #3498db;
            --danger-color: #e74c3c;
            --warning-color: #f39c12;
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
            margin-bottom: 20px;
        }
        
        .student-row {
            border-left: 4px solid #dc3545;
            transition: all 0.3s ease;
        }
        
        .student-row:hover {
            transform: translateX(5px);
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.1);
        }
        
        .btn-mise-en-demeure {
            background: linear-gradient(135deg, #e74c3c, #c0392b);
            border: none;
            border-radius: 8px;
            padding: 8px 25px;
            font-weight: 600;
            color: white;
            transition: all 0.3s ease;
        }
        
        .btn-mise-en-demeure:hover {
            background: linear-gradient(135deg, #c0392b, #e74c3c);
            transform: translateY(-2px);
        }
        
        .badge-mise-1 {
            background: linear-gradient(135deg, #ffc107, #e0a800);
            font-size: 0.8em;
            padding: 6px 10px;
        }
        
        .badge-mise-2 {
            background: linear-gradient(135deg, #fd7e14, #e8590c);
            font-size: 0.8em;
            padding: 6px 10px;
        }
        
        .badge-mise-3 {
            background: linear-gradient(135deg, #8b0000, #a00000);
            font-size: 0.8em;
            padding: 6px 10px;
        }
        
        .nav-btn {
            border-radius: 8px;
            margin: 0 2px;
            padding: 10px 20px;
            font-weight: 500;
        }
        
        .fade-out {
            opacity: 0;
            transition: opacity 0.5s ease;
        }
        
        #message-container {
            position: fixed;
            top: 20px;
            right: 20px;
            z-index: 1000;
            min-width: 300px;
        }

        .dates-list {
            max-height: 100px;
            overflow-y: auto;
            background: #f8f9fa;
            border: 1px solid #dee2e6;
            border-radius: 4px;
            padding: 8px;
            font-size: 0.85em;
        }

        .dates-list ul {
            margin: 0;
            padding-left: 20px;
        }

        .stat-card {
            background: linear-gradient(135deg, #667eea, #764ba2);
            color: white;
            text-align: center;
            padding: 20px;
            border-radius: 12px;
        }
        
        .stat-number {
            font-size: 2.5rem;
            font-weight: bold;
            margin-bottom: 0;
        }
        
        .stat-label {
            font-size: 0.9rem;
            opacity: 0.9;
        }

        .info-bubble {
            background: #e3f2fd;
            border: 1px solid #2196f3;
            border-radius: 8px;
            padding: 15px;
            margin: 15px 0;
        }

        .email-info {
            background: #d1ecf1;
            border: 1px solid #bee5eb;
            border-radius: 8px;
            padding: 15px;
            margin: 15px 0;
        }

        .jour-etude {
            color: #28a745;
            font-weight: bold;
        }

        .jour-non-etude {
            color: #6c757d;
            font-style: italic;
        }

        .debug-info {
            background: #f8d7da;
            border: 1px solid #f5c6cb;
            border-radius: 8px;
            padding: 15px;
            margin: 15px 0;
        }
        
        .smtp-status {
            background: <?php echo $smtp_config_ready ? '#d4edda' : '#f8d7da'; ?>;
            border: 1px solid <?php echo $smtp_config_ready ? '#c3e6cb' : '#f5c6cb'; ?>;
            border-radius: 8px;
            padding: 15px;
            margin: 15px 0;
        }
        
        .smtp-status i {
            color: <?php echo $smtp_config_ready ? '#155724' : '#721c24'; ?>;
        }
        
        .logic-info {
            background: #d4edda;
            border: 1px solid #c3e6cb;
            border-radius: 8px;
            padding: 15px;
            margin: 15px 0;
            text-align: center;
        }
        
        .reset-info {
            background: #fff3cd;
            border: 1px solid #ffc107;
            border-radius: 8px;
            padding: 15px;
            margin: 15px 0;
            text-align: center;
        }
        
        .jour-label {
            display: inline-block;
            padding: 2px 8px;
            border-radius: 4px;
            font-size: 0.8em;
            margin-right: 5px;
        }
        
        .jour-dimanche { background: #e3f2fd; color: #1976d2; }
        .jour-lundi { background: #f3e5f5; color: #7b1fa2; }
        .jour-mardi { background: #e8f5e8; color: #388e3c; }
        .jour-mercredi { background: #fff3e0; color: #f57c00; }
        .jour-jeudi { background: #fce4ec; color: #c2185b; }
    </style>
</head>
<body>
    <div class="container mt-4">
        <div class="row">
            <div class="col-12">
                <div class="text-center mb-4">
                    <h2 class="display-5 fw-bold text-warning">
                        <i class="fas fa-exclamation-triangle me-2"></i>Mises en Demeure
                    </h2>
                    <p class="text-muted">Système de mises en demeure pour absences consécutives (jours d'étude uniquement)</p>
                    
                    <!-- Status SMTP -->
                    <div class="smtp-status">
                        <i class="fas <?php echo $smtp_config_ready ? 'fa-check-circle' : 'fa-exclamation-triangle'; ?> me-2"></i>
                        <strong>Statut SMTP :</strong> 
                        <?php if ($smtp_config_ready): ?>
                            <span class="text-success">✅ Configuration SMTP OK</span>
                            <br><small>Emails peuvent être envoyés depuis paramedicalecne@gmail.com</small>
                        <?php else: ?>
                            <span class="text-danger">❌ Problème de configuration SMTP</span>
                            <br><small>Les emails ne pourront pas être envoyés. Vérifiez les logs d'erreurs.</small>
                        <?php endif; ?>
                    </div>
                    
                    <!-- Information sur la logique -->
                    <div class="logic-info">
                        <i class="fas fa-sync-alt me-2"></i>
                        <h5 class="mb-2">🔄 LOGIQUE CORRIGÉE : PRÉSENCE = RÉINITIALISATION 🔄</h5>
                        <p class="mb-1"><strong>Si étudiant présent après dernière mise</strong> → Prochaine mise = <strong>1ère mise</strong></p>
                        <p class="mb-1"><strong>Si étudiant absent après dernière mise</strong> → Prochaine mise = <strong>Mise suivante (2ème ou 3ème)</strong></p>
                        <p class="mb-0"><strong>3 mises en demeure MAXIMUM</strong> → Après = Radiation</p>
                    </div>
                    
                    <div class="reset-info">
                        <i class="fas fa-redo me-2"></i>
                        <h5 class="mb-2">🔄 EXEMPLE DE RÉINITIALISATION</h5>
                        <p class="mb-1">Étudiant a déjà 2 mises → Se présente → Nouvelle absence → <strong>1ère mise</strong> (pas 3ème!)</p>
                        <p class="mb-0">Étudiant a déjà 3 mises → Se présente → Nouvelle absence → <strong>Radiation directe</strong> (3 mises déjà atteintes)</p>
                    </div>
                    
                    <div class="email-info">
                        <i class="fas fa-envelope me-2"></i>
                        <strong>Tous les emails sont envoyés depuis : paramedicalecne@gmail.com</strong>
                        <br>
                        <small><strong>Le directeur (infspm25000@gmail.com) reçoit une copie de TOUTES les mises en demeure</strong></small>
                    </div>
                    
                    <!-- Debug info -->
                    <div class="debug-info">
                        <i class="fas fa-bug me-2"></i>
                        <strong>Statut de détection :</strong> 
                        <span class="badge <?php echo count($etudiants_sequences) > 0 ? 'bg-success' : 'bg-danger'; ?>">
                            <?php echo count($etudiants_sequences); ?> étudiant(s) détecté(s)
                        </span>
                        <br>
                        <small>Période analysée : 60 derniers jours | Jours d'étude uniquement : Dimanche à Jeudi</small>
                    </div>
                </div>

                <!-- Container pour les messages -->
                <div id="message-container"></div>

                <!-- Navigation -->
                <div class="card mb-4">
                    <div class="card-body text-center">
                        <div class="btn-group" role="group">
                            <a href="gerer_absences.php" class="btn btn-outline-primary nav-btn">Gérer les Absences</a>
                            <a href="suivi_absences.php" class="btn btn-outline-primary nav-btn">Suivi des Absences</a>
                            <a href="absences_justifier.php" class="btn btn-outline-info nav-btn">Absences à Justifier</a>
                            <a href="mise_en_demeure.php" class="btn btn-warning nav-btn active">Mise en Demeure</a>
                            <a href="radiation.php" class="btn btn-outline-danger nav-btn">Radiation</a>
                            <a href="conseil_discipline.php" class="btn btn-outline-dark nav-btn">Conseil de Discipline</a>
                            <a href="consulter_justifications.php" class="btn btn-outline-success nav-btn">Consulter Justifications</a>
                            <a href="absences_recurrentes.php" class="btn btn-outline-warning nav-btn">Absences Récurrentes</a>
                            <a href="statistiques.php" class="btn btn-outline-success nav-btn">Statistiques</a>
                        </div>
                    </div>
                </div>

                <!-- Cartes de statistiques -->
                <div class="row mb-4">
                    <div class="col-md-4">
                        <div class="stat-card" style="background: linear-gradient(135deg, #e74c3c, #c0392b);">
                            <?php
                            $count_mise_1 = array_reduce($etudiants_sequences, function($carry, $item) {
                                return $carry + ($item['numero_mise'] == 1 ? 1 : 0);
                            }, 0);
                            ?>
                            <div class="stat-number"><?php echo $count_mise_1; ?></div>
                            <div class="stat-label">1ère Mise en Demeure</div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="stat-card" style="background: linear-gradient(135deg, #fd7e14, #e8590c);">
                            <?php
                            $count_mise_2 = array_reduce($etudiants_sequences, function($carry, $item) {
                                return $carry + ($item['numero_mise'] == 2 ? 1 : 0);
                            }, 0);
                            ?>
                            <div class="stat-number"><?php echo $count_mise_2; ?></div>
                            <div class="stat-label">2ème Mise en Demeure</div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="stat-card" style="background: linear-gradient(135deg, #8b0000, #a00000);">
                            <?php
                            $count_mise_3 = array_reduce($etudiants_sequences, function($carry, $item) {
                                return $carry + ($item['numero_mise'] == 3 ? 1 : 0);
                            }, 0);
                            ?>
                            <div class="stat-number"><?php echo $count_mise_3; ?></div>
                            <div class="stat-label">3ème Mise (Dernière)</div>
                        </div>
                    </div>
                </div>

                <!-- Information sur le système -->
                <div class="info-bubble">
                    <h6 class="fw-bold"><i class="fas fa-info-circle me-2"></i>Exemples concrets du fonctionnement CORRIGÉ</h6>
                    
                    <p class="mb-2"><strong>Exemple 1 : Étudiant se présente après 2 mises</strong></p>
                    <ul class="mb-3">
                        <li>Janvier: 3 jours absents → <strong>1ère mise</strong></li>
                        <li>Février: 3 jours absents → <strong>2ème mise</strong></li>
                        <li><strong>Mars: Présent pendant 1 jour</strong> → <strong>COMPTEUR RÉINITIALISÉ</strong></li>
                        <li>Avril: 3 jours absents → <strong>1ère mise</strong> (pas 3ème!)</li>
                    </ul>
                    
                    <p class="mb-2"><strong>Exemple 2 : Étudiant ne se présente pas</strong></p>
                    <ul class="mb-0">
                        <li>Janvier: 3 jours absents → <strong>1ère mise</strong></li>
                        <li>Février: 3 jours absents → <strong>2ème mise</strong></li>
                        <li>Mars: 3 jours absents → <strong>3ème mise</strong> (dernière chance)</li>
                        <li>Avril: 1 jour absent → <strong>Radiation directe</strong> (3 mises déjà atteintes)</li>
                    </ul>
                </div>

                <!-- Étudiants avec séquences d'absence -->
                <div class="card">
                    <div class="card-header bg-warning text-dark">
                        <h5 class="mb-0">
                            <i class="fas fa-exclamation-triangle me-2"></i>
                            Étudiants avec 3 jours d'étude consécutifs d'absence
                            <span class="badge bg-danger float-end fs-6">
                                <?php echo count($etudiants_sequences); ?> étudiant(s)
                            </span>
                        </h5>
                    </div>
                    <div class="card-body">
                        <?php if(!empty($etudiants_sequences)): ?>
                            <div class="table-responsive">
                                <table class="table table-hover">
                                    <thead class="table-light">
                                        <tr>
                                            <th>#</th>
                                            <th>Étudiant</th>
                                            <th>Spécialité</th>
                                            <th>Jours consécutifs</th>
                                            <th>Dates d'absence (jours d'étude)</th>
                                            <th>Mise à envoyer</th>
                                            <th class="text-center">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody id="miseEnDemeureTable">
                                        <?php foreach($etudiants_sequences as $index => $data): 
                                            $etudiant = $data['etudiant'];
                                            $info_etudiant = getInfoEtudiant($db, $etudiant['specialite_id'], $etudiant['annee_etude_id']);
                                            
                                            // Récupérer le nombre total de mises déjà envoyées
                                            $query_count = "SELECT COUNT(*) as total_mises FROM mises_en_demeure WHERE etudiant_id = ?";
                                            $stmt_count = $db->prepare($query_count);
                                            $stmt_count->execute([$etudiant['id']]);
                                            $count_result = $stmt_count->fetch(PDO::FETCH_ASSOC);
                                            $total_mises = $count_result['total_mises'];
                                            
                                            // Vérifier si l'étudiant s'est présenté après la dernière mise
                                            $present_apres = etudiantPresentApresDerniereMise($db, $etudiant['id']);
                                            $reset_text = $present_apres ? "<br><small class='text-success'><i class='fas fa-redo'></i> Compteur réinitialisé (présence)</small>" : "";
                                        ?>
                                        <tr class="student-row" id="mise-<?php echo $etudiant['id']; ?>">
                                            <td class="fw-bold"><?php echo $index + 1; ?></td>
                                            <td>
                                                <strong><?php echo $etudiant['nom'] . ' ' . $etudiant['prenom']; ?></strong>
                                                <br><small class="text-muted"><?php echo $etudiant['matricule']; ?></small>
                                                <br><small class="text-primary"><i class="fas fa-envelope"></i> <?php echo $etudiant['email']; ?></small>
                                                <br><small class="text-info"><i class="fas fa-history"></i> <?php echo $total_mises; ?> mise(s) déjà envoyée(s)</small>
                                                <?php echo $reset_text; ?>
                                            </td>
                                            <td><?php echo $info_etudiant['specialite'] . ' - ' . $info_etudiant['annee']; ?></td>
                                            <td>
                                                <span class="badge bg-danger">
                                                    <?php echo $data['jours_consecutifs']; ?> jours
                                                </span>
                                            </td>
                                            <td>
                                                <div class="dates-list">
                                                    <ul class="mb-0">
                                                        <?php foreach($data['dates_absence'] as $date): 
                                                            $jour_anglais = date('l', strtotime($date));
                                                            $jour_francais = traduireJour($jour_anglais);
                                                            $classe_jour = '';
                                                            switch($jour_anglais) {
                                                                case 'Sunday': $classe_jour = 'jour-dimanche'; break;
                                                                case 'Monday': $classe_jour = 'jour-lundi'; break;
                                                                case 'Tuesday': $classe_jour = 'jour-mardi'; break;
                                                                case 'Wednesday': $classe_jour = 'jour-mercredi'; break;
                                                                case 'Thursday': $classe_jour = 'jour-jeudi'; break;
                                                            }
                                                        ?>
                                                        <li>
                                                            <span class="jour-label <?php echo $classe_jour; ?>"><?php echo $jour_francais[0]; ?></span>
                                                            <span class="jour-etude"><?php echo $jour_francais; ?> <?php echo date('d/m/Y', strtotime($date)); ?></span>
                                                        </li>
                                                        <?php endforeach; ?>
                                                    </ul>
                                                </div>
                                            </td>
                                            <td>
                                                <?php if($data['numero_mise'] == 1): ?>
                                                <span class="badge badge-mise-1">
                                                    <i class="fas fa-envelope me-1"></i> 1ère mise
                                                </span>
                                                <?php elseif($data['numero_mise'] == 2): ?>
                                                <span class="badge badge-mise-2">
                                                    <i class="fas fa-envelope me-1"></i> 2ème mise
                                                </span>
                                                <?php else: ?>
                                                <span class="badge badge-mise-3">
                                                    <i class="fas fa-radiation-alt me-1"></i> 3ème mise
                                                </span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-center">
                                                <?php if ($smtp_config_ready): ?>
                                                <button type="button" class="btn btn-mise-en-demeure" 
                                                        onclick="envoyerMiseEnDemeure(<?php echo $etudiant['id']; ?>, '<?php echo htmlspecialchars($etudiant['nom'] . ' ' . $etudiant['prenom'], ENT_QUOTES); ?>', <?php echo $data['numero_mise']; ?>)">
                                                    <i class="fas <?php echo $data['numero_mise'] == 3 ? 'fa-radiation-alt' : 'fa-envelope'; ?> me-1"></i>
                                                    <?php if($data['numero_mise'] == 3): ?>
                                                    Envoyer 3ème mise (Dernière)
                                                    <?php else: ?>
                                                    Envoyer <?php echo $data['numero_mise']; ?>ère mise
                                                    <?php endif; ?>
                                                </button>
                                                <?php else: ?>
                                                <button type="button" class="btn btn-mise-en-demeure disabled" 
                                                        title="SMTP non configuré">
                                                    <i class="fas fa-exclamation-triangle me-1"></i>
                                                    SMTP non configuré
                                                </button>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php else: ?>
                            <div class="text-center py-4">
                                <i class="fas fa-check-circle fa-3x text-success mb-3"></i>
                                <h5 class="text-success">Aucun étudiant avec 3 jours consécutifs d'absence</h5>
                                <p class="text-muted">Aucun étudiant n'a accumulé 3 jours complets d'absence consécutifs (jours d'étude uniquement).</p>
                                <div class="alert alert-info mt-3">
                                    <i class="fas fa-lightbulb me-2"></i>
                                    <strong>Le système surveille en permanence</strong> - 
                                    Dès qu'un étudiant aura 3 jours complets d'absence consécutifs (dimanche à jeudi), il apparaîtra ici automatiquement.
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
        function envoyerMiseEnDemeure(etudiantId, nomEtudiant, numeroMise) {
            console.log('Envoi mise en demeure pour:', etudiantId, nomEtudiant, 'N°:', numeroMise);
            
            let message = `Voulez-vous envoyer la ${numeroMise}ère mise en demeure à ${nomEtudiant} ?\n\n`;
            
            if (numeroMise == 1) {
                message += `C'est la PREMIÈRE mise en demeure pour 3 jours d'absence consécutifs (jours d'étude uniquement).\n`;
                message += `Si l'étudiant s'est présenté après sa dernière mise, le compteur a été réinitialisé.\n`;
            } else if (numeroMise == 2) {
                message += `C'est la DEUXIÈME mise en demeure pour 3 jours d'absence consécutifs (jours d'étude uniquement).\n`;
                message += `L'étudiant n'a pas été présent depuis sa dernière mise.\n`;
            } else {
                message += `C'est la TROISIÈME mise en demeure pour 3 jours d'absence consécutifs (jours d'étude uniquement).\n`;
                message += `⚠️ ATTENTION : C'est la DERNIÈRE mise en demeure.\n`;
                message += `Toute nouvelle absence après cette mise entraînera la radiation définitive.\n`;
            }
            
            message += `\nL'étudiant recevra un email avec les détails de ses absences.\n`;
            message += `Le directeur recevra une copie de cet email.\n\n`;
            message += `Emails envoyés depuis : paramedicalecne@gmail.com\n`;
            message += `Copie envoyée au directeur : infspm25000@gmail.com\n\n`;
            message += `Confirmez-vous l'envoi de cette mise en demeure ?`;
            
            if (!confirm(message)) {
                return;
            }
            
            // Désactiver le bouton
            const button = event.target;
            button.disabled = true;
            button.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i> Envoi...';
            
            // Envoyer la requête AJAX
            const formData = new FormData();
            formData.append('action', 'envoyer_mise_en_demeure');
            formData.append('etudiant_id', etudiantId);
            formData.append('numero_mise', numeroMise);
            
            fetch('mise_en_demeure.php', {
                method: 'POST',
                body: formData
            })
            .then(response => {
                // D'abord vérifier si la réponse est du JSON
                const contentType = response.headers.get("content-type");
                if (!contentType || !contentType.includes("application/json")) {
                    throw new TypeError("La réponse n'est pas du JSON");
                }
                return response.json();
            })
            .then(data => {
                if (data.success) {
                    // Afficher le message de succès
                    showMessage(data.message, 'success');
                    
                    // Faire disparaître la ligne avec animation
                    const row = document.getElementById('mise-' + etudiantId);
                    if (row) {
                        row.classList.add('fade-out');
                        
                        setTimeout(() => {
                            row.remove();
                            
                            // Mettre à jour le compteur
                            const badge = document.querySelector('.card-header .badge');
                            if (badge) {
                                const currentText = badge.textContent;
                                const currentCount = parseInt(currentText);
                                badge.textContent = (currentCount - 1) + ' étudiant(s)';
                            }
                            
                            // Recharger la page après 3 secondes pour mettre à jour les statistiques
                            setTimeout(() => {
                                location.reload();
                            }, 3000);
                        }, 500);
                    }
                    
                } else {
                    showMessage(data.message, 'danger');
                    // Réactiver le bouton en cas d'erreur
                    button.disabled = false;
                    if (numeroMise == 3) {
                        button.innerHTML = `<i class="fas fa-radiation-alt me-1"></i> Envoyer 3ème mise (Dernière)`;
                    } else {
                        button.innerHTML = `<i class="fas fa-envelope me-1"></i> Envoyer ${numeroMise}ère mise`;
                    }
                }
            })
            .catch(error => {
                console.error('Erreur:', error);
                showMessage('Erreur de communication avec le serveur: ' + error.message, 'danger');
                // Réactiver le bouton en cas d'erreur
                button.disabled = false;
                if (numeroMise == 3) {
                    button.innerHTML = `<i class="fas fa-radiation-alt me-1"></i> Envoyer 3ème mise (Dernière)`;
                } else {
                    button.innerHTML = `<i class="fas fa-envelope me-1"></i> Envoyer ${numeroMise}ère mise`;
                }
            });
        }
        
        function showMessage(message, type) {
            const messageContainer = document.getElementById('message-container');
            const alertDiv = document.createElement('div');
            alertDiv.className = `alert alert-${type} alert-dismissible fade show`;
            alertDiv.innerHTML = `
                <i class="fas ${type === 'success' ? 'fa-check-circle' : 'fa-exclamation-circle'} me-2"></i>
                ${message.replace(/\n/g, '<br>')}
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            `;
            messageContainer.appendChild(alertDiv);
            
            // Auto-supprimer après 7 secondes pour les messages longs
            setTimeout(() => {
                if (alertDiv.parentNode) {
                    alertDiv.remove();
                }
            }, 7000);
        }

        // Actualisation automatique toutes les 5 minutes
        setTimeout(() => {
            location.reload();
        }, 300000);
    </script>
</body>
</html>