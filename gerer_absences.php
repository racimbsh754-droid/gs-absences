<?php
// ACTIVER LE DEBUG - À METTRE EN TOUT DÉBUT DU FICHIER
error_reporting(E_ALL);
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);

session_start();
require_once "config/database.php";

$database = new Database();
$db = $database->getConnection();

// Récupérer les spécialités
$query_specialites = "SELECT * FROM specialites ORDER BY nom";
$stmt_specialites = $db->prepare($query_specialites);
$stmt_specialites->execute();

// Récupérer les périodes
$query_periodes = "SELECT * FROM periodes ORDER BY id";
$stmt_periodes = $db->prepare($query_periodes);
$stmt_periodes->execute();

// Variables pour le traitement
$etudiants = [];
$specialite_nom = "";
$annee_nom = "";
$periode_nom = "";
$show_students = false;

// CALCUL DU NOMBRE D'ALERTES POUR MISE EN DEMEURE (3+ absences dans 30 jours)
$total_alertes_mise = 0;
try {
    $query_mise_demeure = "
        SELECT COUNT(DISTINCT e.id) as total_mise
        FROM etudiants e 
        JOIN absences a ON e.id = a.etudiant_id 
        WHERE a.date_absence >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
        AND e.id NOT IN (
            SELECT etudiant_id FROM mises_en_demeure 
            WHERE date_envoi >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
        )
        AND e.est_radie = 0
        GROUP BY e.id 
        HAVING COUNT(DISTINCT a.date_absence) >= 3
    ";
    $stmt_mise = $db->prepare($query_mise_demeure);
    $stmt_mise->execute();
    $result_mise = $stmt_mise->fetch(PDO::FETCH_ASSOC);
    $total_alertes_mise = $result_mise['total_mise'] ?? 0;
    
} catch(Exception $e) {
    $total_alertes_mise = 0;
}

// CALCUL DU NOMBRE D'ÉTUDIANTS POUR RADIATION (3 mises en demeure)
$total_alertes_radiation = 0;
try {
    $query_radiation = "
        SELECT COUNT(*) as total_radiation
        FROM (
            SELECT e.id
            FROM etudiants e 
            JOIN mises_en_demeure m ON e.id = m.etudiant_id 
            WHERE e.est_radie = 0 
            GROUP BY e.id 
            HAVING COUNT(m.id) >= 3
        ) as radiation_candidates
    ";
    $stmt_radiation = $db->prepare($query_radiation);
    $stmt_radiation->execute();
    $result_radiation = $stmt_radiation->fetch(PDO::FETCH_ASSOC);
    $total_alertes_radiation = $result_radiation['total_radiation'] ?? 0;
    
} catch(Exception $e) {
    $total_alertes_radiation = 0;
}

// CALCUL DU NOMBRE D'ÉTUDIANTS POUR CONSEIL DE DISCIPLINE (10+ absences dans 90 jours)
$total_alertes_conseil = 0;
try {
    $query_conseil_count = "
        SELECT COUNT(DISTINCT e.id) as total_conseil
        FROM etudiants e 
        JOIN absences a ON e.id = a.etudiant_id 
        WHERE a.date_absence >= DATE_SUB(CURDATE(), INTERVAL 90 DAY)
        AND e.id NOT IN (
            SELECT etudiant_id FROM conseils_discipline 
            WHERE date_conseil >= DATE_SUB(CURDATE(), INTERVAL 90 DAY)
        )
        AND e.est_radie = 0
        GROUP BY e.id 
        HAVING COUNT(DISTINCT a.date_absence) >= 10
    ";
    $stmt_conseil = $db->prepare($query_conseil_count);
    $stmt_conseil->execute();
    $result_conseil = $stmt_conseil->fetch(PDO::FETCH_ASSOC);
    $total_alertes_conseil = $result_conseil['total_conseil'] ?? 0;
    
} catch(Exception $e) {
    $total_alertes_conseil = 0;
}

// Traitement du formulaire de sélection
if(isset($_POST['afficher_etudiants'])) {
    $specialite_id = $_POST['specialite_id'];
    $annee_id = $_POST['annee_id'];
    $periode_id = $_POST['periode_id'];
    $date_absence = $_POST['date_absence'];
    $show_students = true;
    
    // Récupérer le nom de la spécialité et de l'année pour l'affichage
    $query_spec = "SELECT nom FROM specialites WHERE id = ?";
    $stmt_spec = $db->prepare($query_spec);
    $stmt_spec->execute([$specialite_id]);
    $specialite_nom = $stmt_spec->fetchColumn();
    
    $query_annee = "SELECT nom FROM annees_etude WHERE id = ?";
    $stmt_annee = $db->prepare($query_annee);
    $stmt_annee->execute([$annee_id]);
    $annee_nom = $stmt_annee->fetchColumn();
    
    $query_periode = "SELECT nom FROM periodes WHERE id = ?";
    $stmt_periode = $db->prepare($query_periode);
    $stmt_periode->execute([$periode_id]);
    $periode_nom = $stmt_periode->fetchColumn();
    
    // Récupérer les étudiants de la spécialité et année sélectionnées (EXCLURE LES RADIÉS)
    $query_etudiants = "SELECT e.* FROM etudiants e 
                        WHERE e.specialite_id = ? 
                        AND e.annee_etude_id = ? 
                        AND e.est_radie = 0
                        ORDER BY e.nom, e.prenom";
    $stmt_etudiants = $db->prepare($query_etudiants);
    $stmt_etudiants->execute([$specialite_id, $annee_id]);
    $etudiants = $stmt_etudiants->fetchAll(PDO::FETCH_ASSOC);
}

// Traitement de l'enregistrement des absences
if(isset($_POST['enregistrer_absences'])) {
    $specialite_id = $_POST['specialite_id'];
    $annee_id = $_POST['annee_id'];
    $periode_id = $_POST['periode_id'];
    $date_absence = $_POST['date_absence'];
    $absents = $_POST['absents'] ?? [];
    $retards = $_POST['retards'] ?? [];
    
    // Récupérer les noms pour l'affichage
    $query_spec = "SELECT nom FROM specialites WHERE id = ?";
    $stmt_spec = $db->prepare($query_spec);
    $stmt_spec->execute([$specialite_id]);
    $specialite_nom = $stmt_spec->fetchColumn();
    
    $query_annee = "SELECT nom FROM annees_etude WHERE id = ?";
    $stmt_annee = $db->prepare($query_annee);
    $stmt_annee->execute([$annee_id]);
    $annee_nom = $stmt_annee->fetchColumn();
    
    $query_periode = "SELECT nom FROM periodes WHERE id = ?";
    $stmt_periode = $db->prepare($query_periode);
    $stmt_periode->execute([$periode_id]);
    $periode_nom = $stmt_periode->fetchColumn();
    
    // Démarrer une transaction
    $db->beginTransaction();
    
    try {
        // Supprimer les absences et retards existants pour cette date/période/classe
        $query_delete_absences = "DELETE a FROM absences a 
                                INNER JOIN etudiants e ON a.etudiant_id = e.id 
                                WHERE e.specialite_id = ? 
                                AND e.annee_etude_id = ? 
                                AND a.date_absence = ? 
                                AND a.periode_id = ?
                                AND e.est_radie = 0";
        $stmt_delete_absences = $db->prepare($query_delete_absences);
        $stmt_delete_absences->execute([$specialite_id, $annee_id, $date_absence, $periode_id]);
        
        $query_delete_retards = "DELETE r FROM retards r 
                               INNER JOIN etudiants e ON r.etudiant_id = e.id 
                               WHERE e.specialite_id = ? 
                               AND e.annee_etude_id = ? 
                               AND r.date_retard = ? 
                               AND r.periode_id = ?
                               AND e.est_radie = 0";
        $stmt_delete_retards = $db->prepare($query_delete_retards);
        $stmt_delete_retards->execute([$specialite_id, $annee_id, $date_absence, $periode_id]);
        
        // Enregistrer les absences (uniquement pour les étudiants non radiés)
        foreach($absents as $etudiant_id) {
            // Vérifier que l'étudiant n'est pas radié avant d'enregistrer
            $query_check = "SELECT est_radie FROM etudiants WHERE id = ?";
            $stmt_check = $db->prepare($query_check);
            $stmt_check->execute([$etudiant_id]);
            $est_radie = $stmt_check->fetchColumn();
            
            if (!$est_radie) {
                $query = "INSERT INTO absences (etudiant_id, date_absence, periode_id) 
                          VALUES (?, ?, ?)";
                $stmt = $db->prepare($query);
                $stmt->execute([$etudiant_id, $date_absence, $periode_id]);
            }
        }
        
        // Enregistrer les retards (uniquement pour les étudiants non radiés)
        foreach($retards as $etudiant_id) {
            // Vérifier que l'étudiant n'est pas radié avant d'enregistrer
            $query_check = "SELECT est_radie FROM etudiants WHERE id = ?";
            $stmt_check = $db->prepare($query_check);
            $stmt_check->execute([$etudiant_id]);
            $est_radie = $stmt_check->fetchColumn();
            
            if (!$est_radie) {
                $query = "INSERT INTO retards (etudiant_id, date_retard, periode_id) 
                          VALUES (?, ?, ?)";
                $stmt = $db->prepare($query);
                $stmt->execute([$etudiant_id, $date_absence, $periode_id]);
            }
        }
        
        $db->commit();
        $message_success = "Absences et retards enregistrés avec succès pour le " . $date_absence;
        
        // Vérifier si des étudiants doivent être mis en demeure après l'enregistrement des absences
        verifierMisesEnDemeure($db);
        
        // Recharger les étudiants (uniquement non radiés)
        $query_etudiants = "SELECT e.* FROM etudiants e 
                            WHERE e.specialite_id = ? 
                            AND e.annee_etude_id = ? 
                            AND e.est_radie = 0
                            ORDER BY e.nom, e.prenom";
        $stmt_etudiants = $db->prepare($query_etudiants);
        $stmt_etudiants->execute([$specialite_id, $annee_id]);
        $etudiants = $stmt_etudiants->fetchAll(PDO::FETCH_ASSOC);
        
    } catch(Exception $e) {
        $db->rollBack();
        $message_error = "Erreur lors de l'enregistrement : " . $e->getMessage();
    }
}

// Fonction pour vérifier et créer les mises en demeure automatiquement
function verifierMisesEnDemeure($db) {
    try {
        // Récupérer les étudiants éligibles pour mise en demeure (uniquement non radiés)
        $query_etudiants_eligibles = "
            SELECT e.id, e.nom, e.prenom, e.matricule, COUNT(DISTINCT a.date_absence) as nb_absences
            FROM etudiants e 
            JOIN absences a ON e.id = a.etudiant_id 
            WHERE a.date_absence >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
            AND e.id NOT IN (
                SELECT etudiant_id FROM mises_en_demeure 
                WHERE date_envoi >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
            )
            AND e.est_radie = 0
            GROUP BY e.id, e.nom, e.prenom, e.matricule
            HAVING COUNT(DISTINCT a.date_absence) >= 3
        ";
        
        $stmt = $db->prepare($query_etudiants_eligibles);
        $stmt->execute();
        $etudiants_eligibles = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // Créer les mises en demeure
        $count = 0;
        foreach($etudiants_eligibles as $etudiant) {
            $query_insert = "INSERT INTO mises_en_demeure (etudiant_id, date_envoi, nb_absences, statut) 
                            VALUES (?, CURDATE(), ?, 'envoyée')";
            $stmt_insert = $db->prepare($query_insert);
            $stmt_insert->execute([$etudiant['id'], $etudiant['nb_absences']]);
            $count++;
        }
        
        return $count;
        
    } catch(Exception $e) {
        error_log("Erreur lors de la vérification des mises en demeure: " . $e->getMessage());
        return 0;
    }
}

// Vérifier les mises en demeure au chargement de la page
$nouvelle_mise_en_demeure = verifierMisesEnDemeure($db);
if ($nouvelle_mise_en_demeure > 0) {
    // Recalculer le nombre d'alertes après la création des mises en demeure
    $stmt_mise->execute();
    $result_mise = $stmt_mise->fetch(PDO::FETCH_ASSOC);
    $total_alertes_mise = $result_mise['total_mise'] ?? 0;
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gérer les Absences et Retards</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        :root {
            --primary-color: #2c3e50;
            --secondary-color: #3498db;
            --success-color: #27ae60;
            --warning-color: #f39c12;
            --danger-color: #e74c3c;
            --dark-color: #34495e;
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
            transition: transform 0.3s ease;
        }
        
        .card:hover {
            transform: translateY(-5px);
        }
        
        .card-header {
            border-radius: 12px 12px 0 0 !important;
            font-weight: 600;
        }
        
        .student-list {
            max-height: 500px;
            overflow-y: auto;
        }
        
        .student-item {
            border-left: 4px solid var(--secondary-color);
            transition: all 0.3s ease;
            border-radius: 8px;
        }
        
        .student-item:hover {
            transform: translateX(5px);
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.1);
        }
        
        .absent-checkbox:checked + label {
            background: linear-gradient(135deg, #ff6b6b, #ee5a52);
            color: white;
        }
        
        .retard-checkbox:checked + label {
            background: linear-gradient(135deg, #feca57, #ff9ff3);
            color: white;
        }
        
        .form-check-label {
            cursor: pointer;
            padding: 15px;
            border-radius: 8px;
            transition: all 0.3s ease;
            border: 2px solid transparent;
        }
        
        .nav-tabs .nav-link {
            border: none;
            color: var(--primary-color);
            font-weight: 500;
            padding: 12px 25px;
        }
        
        .nav-tabs .nav-link.active {
            background: var(--secondary-color);
            color: white;
            border-radius: 8px;
        }
        
        .btn-primary {
            background: linear-gradient(135deg, var(--secondary-color), #2980b9);
            border: none;
            border-radius: 8px;
            padding: 10px 25px;
            font-weight: 600;
        }
        
        .btn-success {
            background: linear-gradient(135deg, var(--success-color), #2ecc71);
            border: none;
            border-radius: 8px;
            padding: 12px 30px;
            font-weight: 600;
        }
        
        .stat-badge {
            font-size: 0.9em;
            padding: 8px 15px;
            border-radius: 20px;
        }
        
        .form-control, .form-select {
            border-radius: 8px;
            border: 2px solid #e9ecef;
            padding: 10px 15px;
        }
        
        .form-control:focus, .form-select:focus {
            border-color: var(--secondary-color);
            box-shadow: 0 0 0 0.2rem rgba(52, 152, 219, 0.25);
        }
        
        .alert {
            border: none;
            border-radius: 8px;
            border-left: 4px solid;
        }
        
        .student-list::-webkit-scrollbar {
            width: 8px;
        }
        
        .student-list::-webkit-scrollbar-track {
            background: #f1f1f1;
            border-radius: 4px;
        }
        
        .student-list::-webkit-scrollbar-thumb {
            background: var(--secondary-color);
            border-radius: 4px;
        }
        
        .btn-group .btn {
            border-radius: 8px;
            margin: 0 2px;
            padding: 10px 20px;
            font-weight: 500;
        }
        
        .alert-badge {
            position: absolute;
            top: -8px;
            right: -8px;
            background: linear-gradient(135deg, var(--danger-color), #c0392b);
            color: white;
            border-radius: 50%;
            width: 20px;
            height: 20px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 0.7em;
            font-weight: bold;
        }

        .notification-bubble {
            position: relative;
        }

        .btn-outline-danger {
            border-color: var(--danger-color);
            color: var(--danger-color);
        }

        .btn-outline-danger:hover {
            background-color: var(--danger-color);
            color: white;
        }

        .btn-outline-dark {
            border-color: var(--dark-color);
            color: var(--dark-color);
        }

        .btn-outline-dark:hover {
            background-color: var(--dark-color);
            color: white;
        }

        .pulse-alert {
            animation: pulse 2s infinite;
        }

        @keyframes pulse {
            0% { transform: scale(1); }
            50% { transform: scale(1.05); }
            100% { transform: scale(1); }
        }

        .nav-btn.active {
            background: var(--secondary-color) !important;
            color: white !important;
        }

        .auto-alert-info {
            background: linear-gradient(135deg, #ffeaa7, #fab1a0);
            border-left: 4px solid #e17055;
        }

        .settings-dropdown {
            min-width: 200px;
        }

        .export-section {
            background: linear-gradient(135deg, #a8edea 0%, #fed6e3 100%);
            border-radius: 10px;
            padding: 20px;
            margin-top: 20px;
        }
    </style>
</head>
<body>
    <div class="container mt-4">
        <div class="row">
            <div class="col-12">
                <!-- En-tête avec bouton paramètres -->
                <div class="text-center mb-4 position-relative">
                    <h2 class="display-5 fw-bold text-primary">
                        <i class="fas fa-clipboard-list me-2"></i>Gestion des Absences et Retards
                    </h2>
                    <p class="text-muted">Système complet de gestion des présences étudiantes</p>
                    
                    <!-- Bouton Paramètres -->
                    <div class="position-absolute top-0 end-0">
                        <div class="dropdown">
                            <button class="btn btn-outline-primary dropdown-toggle" type="button" id="parametresDropdown" data-bs-toggle="dropdown" aria-expanded="false">
                                <i class="fas fa-cog me-2"></i>Paramètres
                            </button>
                            <ul class="dropdown-menu dropdown-menu-end settings-dropdown" aria-labelledby="parametresDropdown">
                                <li><a class="dropdown-item" href="#" data-bs-toggle="modal" data-bs-target="#importModal">
                                    <i class="fas fa-file-import me-2"></i>Importer étudiants
                                </a></li>
                                <li><a class="dropdown-item" href="#" data-bs-toggle="modal" data-bs-target="#exportModal">
                                    <i class="fas fa-file-export me-2"></i>Exporter étudiants
                                </a></li>
                                <li><hr class="dropdown-divider"></li>
                                <li><a class="dropdown-item" href="#" data-bs-toggle="modal" data-bs-target="#ajouterEtudiantModal">
                                    <i class="fas fa-user-plus me-2"></i>Ajouter étudiant manuellement
                                </a></li>
                                <li><hr class="dropdown-divider"></li>
                                <li><a class="dropdown-item text-danger" href="#" data-bs-toggle="modal" data-bs-target="#viderTableModal">
                                    <i class="fas fa-trash-alt me-2"></i>Vider la table étudiants
                                </a></li>
                            </ul>
                        </div>
                    </div>
                </div>
                
                <?php if(isset($message_success)): ?>
                    <div class="alert alert-success alert-dismissible fade show">
                        <i class="fas fa-check-circle me-2"></i>
                        <?php echo $message_success; ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                <?php endif; ?>
                
                <?php if(isset($message_error)): ?>
                    <div class="alert alert-danger alert-dismissible fade show">
                        <i class="fas fa-exclamation-triangle me-2"></i>
                        <?php echo $message_error; ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                <?php endif; ?>

                <?php if($nouvelle_mise_en_demeure > 0): ?>
                    <div class="alert auto-alert-info alert-dismissible fade show">
                        <i class="fas fa-bell me-2"></i>
                        <strong><?php echo $nouvelle_mise_en_demeure; ?> mise(s) en demeure</strong> ont été générées automatiquement.
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                <?php endif; ?>
                
                <!-- Navigation entre les pages -->
                <div class="card mb-4">
                    <div class="card-body text-center">
                        <div class="btn-group" role="group">
                            <a href="gerer_absences.php" class="btn btn-primary nav-btn active">
                                <i class="fas fa-clipboard-check me-2"></i>Gérer les Absences
                            </a>
                            <a href="suivi_absences.php" class="btn btn-outline-primary nav-btn">
                                <i class="fas fa-chart-line me-2"></i>Suivi des Absences
                            </a>
                            <a href="mise_en_demeure.php" class="btn btn-outline-warning nav-btn notification-bubble <?php echo $total_alertes_mise > 0 ? 'pulse-alert' : ''; ?>">
                                <i class="fas fa-exclamation-triangle me-2"></i>Mise en Demeure
                                <?php if($total_alertes_mise > 0): ?>
                                <span class="alert-badge"><?php echo $total_alertes_mise; ?></span>
                                <?php endif; ?>
                            </a>
                            <a href="radiation.php" class="btn btn-outline-danger nav-btn notification-bubble <?php echo $total_alertes_radiation > 0 ? 'pulse-alert' : ''; ?>">
                                <i class="fas fa-user-slash me-2"></i>Radiation
                                <?php if($total_alertes_radiation > 0): ?>
                                <span class="alert-badge"><?php echo $total_alertes_radiation; ?></span>
                                <?php endif; ?>
                            </a>
                            <a href="conseil_discipline.php" class="btn btn-outline-dark nav-btn notification-bubble <?php echo $total_alertes_conseil > 0 ? 'pulse-alert' : ''; ?>">
                                <i class="fas fa-gavel me-2"></i>Conseil de Discipline
                                <?php if($total_alertes_conseil > 0): ?>
                                <span class="alert-badge"><?php echo $total_alertes_conseil; ?></span>
                                <?php endif; ?>
                            </a>
                            <a href="absences_justifier.php" class="btn btn-outline-info nav-btn">
                                <i class="fas fa-check-circle me-2"></i>Absences à Justifier
                            </a>
                            <a href="consulter_justifications.php" class="btn btn-success nav-btn active">
                                <i class="fas fa-file-alt me-2"></i>Consulter Justifications
                            </a>
                            <a href="absences_recurrentes.php" class="btn btn-warning nav-btn active">
                                <i class="fas fa-redo me-2"></i>Absences Récurrentes
                            </a>
                            <a href="statistiques.php" class="btn btn-outline-success nav-btn">Statistiques</a>
                        </div>
                    </div>
                </div>
                
                <!-- Formulaire de sélection -->
                <div class="card mb-4">
                    <div class="card-header bg-primary text-white">
                        <h5 class="mb-0"><i class="fas fa-filter me-2"></i>Critères de sélection</h5>
                    </div>
                    <div class="card-body">
                        <form method="post" id="selectionForm">
                            <div class="row g-3">
                                <div class="col-md-3">
                                    <label class="form-label fw-bold">Spécialité</label>
                                    <select class="form-select" name="specialite_id" required id="specialiteSelect">
                                        <option value="">Choisir une spécialité</option>
                                        <?php 
                                        $stmt_specialites->execute();
                                        while($specialite = $stmt_specialites->fetch(PDO::FETCH_ASSOC)): 
                                        ?>
                                            <option value="<?php echo $specialite['id']; ?>" 
                                                <?php echo isset($_POST['specialite_id']) && $_POST['specialite_id'] == $specialite['id'] ? 'selected' : ''; ?>>
                                                <?php echo $specialite['nom']; ?> 
                                            </option>
                                        <?php endwhile; ?>
                                    </select>
                                </div>
                                
                                <div class="col-md-3">
                                    <label class="form-label fw-bold">Année d'étude</label>
                                    <select class="form-select" name="annee_id" required id="anneeSelect">
                                        <option value="">Choisir une année</option>
                                    </select>
                                </div>
                                
                                <div class="col-md-3">
                                    <label class="form-label fw-bold">Période</label>
                                    <select class="form-select" name="periode_id" required>
                                        <option value="">Choisir une période</option>
                                        <?php 
                                        $stmt_periodes->execute();
                                        while($periode = $stmt_periodes->fetch(PDO::FETCH_ASSOC)): 
                                        ?>
                                            <option value="<?php echo $periode['id']; ?>"
                                                <?php echo isset($_POST['periode_id']) && $_POST['periode_id'] == $periode['id'] ? 'selected' : ''; ?>>
                                                <?php echo $periode['nom']; ?> 
                                                (<?php echo substr($periode['heure_debut'], 0, 5); ?>-<?php echo substr($periode['heure_fin'], 0, 5); ?>)
                                            </option>
                                        <?php endwhile; ?>
                                    </select>
                                </div>
                                
                                <div class="col-md-3">
                                    <label class="form-label fw-bold">Date</label>
                                    <input type="date" class="form-control" name="date_absence" 
                                           value="<?php echo isset($_POST['date_absence']) ? $_POST['date_absence'] : date('Y-m-d'); ?>" 
                                           required>
                                </div>
                            </div>
                            
                            <div class="mt-4 text-center">
                                <button type="submit" name="afficher_etudiants" class="btn btn-primary btn-lg">
                                    <i class="fas fa-search me-2"></i> Afficher la liste des étudiants
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
                
                <!-- Liste des étudiants (apparaît seulement après sélection) -->
                <?php if($show_students && !empty($etudiants)): ?>
                <div class="card">
                    <div class="card-header bg-success text-white">
                        <h5 class="mb-0">
                            <i class="fas fa-users me-2"></i> 
                            Liste des étudiants - <?php echo $specialite_nom . ' - ' . $annee_nom . ' - ' . $periode_nom . ' - ' . $date_absence; ?>
                            <span class="badge bg-light text-dark float-end fs-6"><?php echo count($etudiants); ?> étudiant(s)</span>
                        </h5>
                    </div>
                    <div class="card-body">
                        <!-- Navigation par onglets -->
                        <ul class="nav nav-tabs mb-4" id="myTab" role="tablist">
                            <li class="nav-item" role="presentation">
                                <button class="nav-link active" id="absences-tab" data-bs-toggle="tab" data-bs-target="#absences" type="button" role="tab">
                                    <i class="fas fa-user-times me-2"></i>Absences
                                </button>
                            </li>
                            <li class="nav-item" role="presentation">
                                <button class="nav-link" id="retards-tab" data-bs-toggle="tab" data-bs-target="#retards" type="button" role="tab">
                                    <i class="fas fa-clock me-2"></i>Retards
                                </button>
                            </li>
                        </ul>
                        
                        <form method="post" id="absenceForm">
                            <input type="hidden" name="specialite_id" value="<?php echo $specialite_id; ?>">
                            <input type="hidden" name="annee_id" value="<?php echo $annee_id; ?>">
                            <input type="hidden" name="periode_id" value="<?php echo $periode_id; ?>">
                            <input type="hidden" name="date_absence" value="<?php echo $date_absence; ?>">
                            
                            <div class="tab-content" id="myTabContent">
                                <!-- Onglet Absences -->
                                <div class="tab-pane fade show active" id="absences" role="tabpanel">
                                    <div class="alert alert-info">
                                        <i class="fas fa-info-circle me-2"></i> 
                                        Cochez les étudiants <strong>absents</strong>. Les étudiants non cochés seront considérés comme présents.
                                    </div>
                                    
                                    <div class="student-list">
                                        <div class="row">
                                            <?php foreach($etudiants as $etudiant): ?>
                                            <div class="col-md-6 mb-3">
                                                <div class="card student-item">
                                                    <div class="card-body py-3">
                                                        <div class="form-check m-0">
                                                            <input class="form-check-input absent-checkbox" 
                                                                   type="checkbox" 
                                                                   name="absents[]" 
                                                                   value="<?php echo $etudiant['id']; ?>" 
                                                                   id="absent_<?php echo $etudiant['id']; ?>">
                                                            <label class="form-check-label w-100 d-block" for="absent_<?php echo $etudiant['id']; ?>">
                                                                <div class="d-flex justify-content-between align-items-center">
                                                                    <div>
                                                                        <strong class="fs-6"><?php echo $etudiant['nom'] . ' ' . $etudiant['prenom']; ?></strong>
                                                                        <br>
                                                                        <small class="text-muted">Matricule: <?php echo $etudiant['matricule']; ?></small>
                                                                    </div>
                                                                    <i class="fas fa-user-times text-danger"></i>
                                                                </div>
                                                            </label>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                </div>
                                
                                <!-- Onglet Retards -->
                                <div class="tab-pane fade" id="retards" role="tabpanel">
                                    <div class="alert alert-warning">
                                        <i class="fas fa-exclamation-triangle me-2"></i> 
                                        Cochez les étudiants <strong>en retard</strong>. Les étudiants non cochés seront considérés comme à l'heure.
                                    </div>
                                    
                                    <div class="student-list">
                                        <div class="row">
                                            <?php foreach($etudiants as $etudiant): ?>
                                            <div class="col-md-6 mb-3">
                                                <div class="card student-item">
                                                    <div class="card-body py-3">
                                                        <div class="form-check m-0">
                                                            <input class="form-check-input retard-checkbox" 
                                                                   type="checkbox" 
                                                                   name="retards[]" 
                                                                   value="<?php echo $etudiant['id']; ?>" 
                                                                   id="retard_<?php echo $etudiant['id']; ?>">
                                                            <label class="form-check-label w-100 d-block" for="retard_<?php echo $etudiant['id']; ?>">
                                                                <div class="d-flex justify-content-between align-items-center">
                                                                    <div>
                                                                        <strong class="fs-6"><?php echo $etudiant['nom'] . ' ' . $etudiant['prenom']; ?></strong>
                                                                        <br>
                                                                        <small class="text-muted">Matricule: <?php echo $etudiant['matricule']; ?></small>
                                                                    </div>
                                                                    <i class="fas fa-clock text-warning"></i>
                                                                </div>
                                                            </label>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            
                            <!-- Panneau de statistiques et enregistrement -->
                            <div class="mt-4 p-4 bg-light rounded">
                                <div class="row align-items-center">
                                    <div class="col-md-4">
                                        <div class="d-flex gap-3">
                                            <span class="stat-badge bg-danger" id="countAbsents">
                                                <i class="fas fa-user-times me-1"></i>
                                                <span id="absentsCount">0</span> absent(s)
                                            </span>
                                            <span class="stat-badge bg-warning" id="countRetards">
                                                <i class="fas fa-clock me-1"></i>
                                                <span id="retardsCount">0</span> retard(s)
                                            </span>
                                        </div>
                                    </div>
                                    <div class="col-md-8 text-end">
                                        <button type="submit" name="enregistrer_absences" class="btn btn-success btn-lg">
                                            <i class="fas fa-save me-2"></i> Enregistrer les absences et retards
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>
                <?php elseif($show_students && empty($etudiants)): ?>
                <div class="alert alert-warning text-center">
                    <i class="fas fa-exclamation-triangle fa-2x mb-3"></i> 
                    <h5>Aucun étudiant trouvé pour les critères sélectionnés.</h5>
                    <p class="mb-0">Veuillez vérifier les paramètres de recherche.</p>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Modal Ajouter Étudiant Manuellement -->
    <div class="modal fade" id="ajouterEtudiantModal" tabindex="-1" aria-labelledby="ajouterEtudiantModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title" id="ajouterEtudiantModalLabel">
                        <i class="fas fa-user-plus me-2"></i>Ajouter un étudiant
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form method="post" action="ajouter_etudiant.php">
                    <div class="modal-body">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label fw-bold">Nom *</label>
                                <input type="text" class="form-control" name="nom" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-bold">Prénom *</label>
                                <input type="text" class="form-control" name="prenom" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-bold">Email</label>
                                <input type="email" class="form-control" name="email">
                                <div class="form-text">Optionnel</div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-bold">Spécialité *</label>
                                <select class="form-select" name="specialite_id" required>
                                    <option value="">Choisir une spécialité</option>
                                    <?php 
                                    $stmt_specialites->execute();
                                    while($specialite = $stmt_specialites->fetch(PDO::FETCH_ASSOC)): 
                                    ?>
                                        <option value="<?php echo $specialite['id']; ?>">
                                            <?php echo $specialite['nom']; ?>
                                        </option>
                                    <?php endwhile; ?>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-bold">Année d'étude *</label>
                                <select class="form-select" name="annee_etude_id" required>
                                    <option value="">Choisir une année</option>
                                    <option value="1">Année 1</option>
                                    <option value="2">Année 2</option>
                                    <option value="3">Année 3</option>
                                    <option value="4">Année 4</option>
                                    <option value="5">Année 5</option>
                                </select>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annuler</button>
                        <button type="submit" class="btn btn-success">
                            <i class="fas fa-save me-2"></i>Enregistrer l'étudiant
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Modal Importer Étudiants -->
    <div class="modal fade" id="importModal" tabindex="-1" aria-labelledby="importModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header bg-info text-white">
                    <h5 class="modal-title" id="importModalLabel">
                        <i class="fas fa-file-import me-2"></i>Importer des étudiants
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form method="post" action="importer_etudiants.php" enctype="multipart/form-data">
                    <div class="modal-body">
                        <div class="alert alert-info">
                            <i class="fas fa-info-circle me-2"></i>
                            <strong>Format Excel requis:</strong><br>
                            <table class="table table-bordered mt-2">
                                <thead class="table-light">
                                    <tr>
                                        <th>Colonne A</th>
                                        <th>Colonne B</th>
                                        <th>Colonne C</th>
                                        <th>Colonne D</th>
                                        <th>Colonne E</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr>
                                        <td><strong>Nom *</strong></td>
                                        <td><strong>Prénom *</strong></td>
                                        <td><strong>Spécialité_ID *</strong></td>
                                        <td><strong>Année_étude_ID *</strong></td>
                                        <td>Email</td>
                                    </tr>
                                    <tr>
                                        <td>Dupont</td>
                                        <td>Jean</td>
                                        <td>1</td>
                                        <td>2</td>
                                        <td>jean.dupont@email.com</td>
                                    </tr>
                                </tbody>
                            </table>
                            <small class="text-muted">* Champs obligatoires. Le matricule sera généré automatiquement.</small>
                        </div>

                        <div class="mb-3">
                            <a href="modele_import_etudiants.php" class="btn btn-outline-success btn-sm">
                                <i class="fas fa-download me-2"></i>Télécharger le modèle Excel
                            </a>
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-bold">Fichier Excel *</label>
                            <input type="file" class="form-control" name="fichier_excel" accept=".xlsx, .xls" required>
                            <div class="form-text">Formats acceptés: .xlsx, .xls</div>
                        </div>
                        
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="ignorer_premiere_ligne" id="ignorerLigne" checked>
                            <label class="form-check-label" for="ignorerLigne">
                                Ignorer la première ligne (en-têtes)
                            </label>
                        </div>

                        <div class="mt-3">
                            <h6>Liste des spécialités disponibles:</h6>
                            <div class="row">
                                <?php
                                $stmt_specialites->execute();
                                while($specialite = $stmt_specialites->fetch(PDO::FETCH_ASSOC)): 
                                ?>
                                <div class="col-md-6">
                                    <small><strong>ID <?php echo $specialite['id']; ?>:</strong> <?php echo $specialite['nom']; ?></small>
                                </div>
                                <?php endwhile; ?>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annuler</button>
                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-upload me-2"></i>Importer
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Modal Exporter Étudiants -->
    <div class="modal fade" id="exportModal" tabindex="-1" aria-labelledby="exportModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header bg-success text-white">
                    <h5 class="modal-title" id="exportModalLabel">
                        <i class="fas fa-file-export me-2"></i>Exporter des étudiants
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form method="post" action="exporter_etudiants.php">
                    <div class="modal-body">
                        <div class="alert alert-info">
                            <i class="fas fa-info-circle me-2"></i>
                            Sélectionnez les critères pour exporter les étudiants.
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label fw-bold">Spécialité</label>
                            <select class="form-select" name="specialite_id" id="exportSpecialite">
                                <option value="">Toutes les spécialités</option>
                                <?php 
                                $stmt_specialites->execute();
                                while($specialite = $stmt_specialites->fetch(PDO::FETCH_ASSOC)): 
                                ?>
                                    <option value="<?php echo $specialite['id']; ?>">
                                        <?php echo $specialite['nom']; ?>
                                    </option>
                                <?php endwhile; ?>
                            </select>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label fw-bold">Année d'étude</label>
                            <select class="form-select" name="annee_etude_id" id="exportAnnee">
                                <option value="">Toutes les années</option>
                                <option value="1">Année 1</option>
                                <option value="2">Année 2</option>
                                <option value="3">Année 3</option>
                                <option value="4">Année 4</option>
                                <option value="5">Année 5</option>
                            </select>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label fw-bold">Statut</label>
                            <select class="form-select" name="statut">
                                <option value="">Tous les statuts</option>
                                <option value="actif">Actifs uniquement</option>
                                <option value="radie">Radiés uniquement</option>
                            </select>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annuler</button>
                        <button type="submit" class="btn btn-success">
                            <i class="fas fa-download me-2"></i>Exporter
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Modal Vider Table Étudiants -->
    <div class="modal fade" id="viderTableModal" tabindex="-1" aria-labelledby="viderTableModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header bg-danger text-white">
                    <h5 class="modal-title" id="viderTableModalLabel">
                        <i class="fas fa-exclamation-triangle me-2"></i>Confirmation
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="alert alert-danger">
                        <h6 class="alert-heading"><i class="fas fa-warning me-2"></i>Attention !</h6>
                        <p class="mb-2">Vous êtes sur le point de <strong>vider complètement la table des étudiants</strong>. Cette action :</p>
                        <ul class="mb-2">
                            <li>Supprimera <strong>tous</strong> les étudiants</li>
                            <li>Supprimera <strong>automatiquement</strong> toutes les absences associées</li>
                            <li>Supprimera <strong>automatiquement</strong> tous les retards associées</li>
                            <li>Supprimera <strong>automatiquement</strong> toutes les mises en demeure associées</li>
                        </ul>
                        <p class="mb-0 fw-bold">Cette action est irréversible !</p>
                    </div>
                    <p>Êtes-vous sûr de vouloir continuer ?</p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                        <i class="fas fa-times me-2"></i>Annuler
                    </button>
                    <form method="post" action="vider_table_etudiants.php" style="display: inline;">
                        <button type="submit" class="btn btn-danger">
                            <i class="fas fa-trash-alt me-2"></i>Oui, vider la table
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // Données des spécialités et leurs années disponibles
        const specialitesData = {
            <?php
            $stmt_specialites->execute();
            $first = true;
            while($specialite = $stmt_specialites->fetch(PDO::FETCH_ASSOC)) {
                if (!$first) echo ",";
                echo "'{$specialite['id']}': {";
                echo "nom: '{$specialite['nom']}', ";
                echo "duree: {$specialite['duree_etudes']}";
                echo "}";
                $first = false;
            }
            ?>
        };

        // Mettre à jour les années disponibles selon la spécialité
        document.getElementById('specialiteSelect').addEventListener('change', function() {
            const specialiteId = this.value;
            const anneeSelect = document.getElementById('anneeSelect');
            
            anneeSelect.innerHTML = '<option value="">Choisir une année</option>';
            
            if (specialiteId && specialitesData[specialiteId]) {
                const duree = specialitesData[specialiteId].duree;
                
                for (let i = 1; i <= duree; i++) {
                    const option = document.createElement('option');
                    option.value = i;
                    option.textContent = `Année ${i}`;
                    anneeSelect.appendChild(option);
                }
            }
        });

        // Initialiser les années si une spécialité est déjà sélectionnée
        document.addEventListener('DOMContentLoaded', function() {
            const specialiteSelect = document.getElementById('specialiteSelect');
            if (specialiteSelect.value) {
                specialiteSelect.dispatchEvent(new Event('change'));
                
                const previousAnneeId = <?php echo isset($_POST['annee_id']) ? $_POST['annee_id'] : 'null'; ?>;
                if (previousAnneeId) {
                    setTimeout(() => {
                        document.getElementById('anneeSelect').value = previousAnneeId;
                    }, 100);
                }
            }
        });

        // Compter le nombre d'absents et de retards
        function updateCounts() {
            const absentsCountElem = document.getElementById('absentsCount');
            const retardsCountElem = document.getElementById('retardsCount');
            
            if (absentsCountElem && retardsCountElem) {
                const absentsChecked = document.querySelectorAll('.absent-checkbox:checked').length;
                const retardsChecked = document.querySelectorAll('.retard-checkbox:checked').length;
                
                absentsCountElem.textContent = absentsChecked;
                retardsCountElem.textContent = retardsChecked;
            }
        }

        // Écouter les changements sur les deux types de cases à cocher
        document.addEventListener('DOMContentLoaded', function() {
            const absentsCheckboxes = document.querySelectorAll('.absent-checkbox');
            const retardsCheckboxes = document.querySelectorAll('.retard-checkbox');
            
            if (absentsCheckboxes.length > 0 && retardsCheckboxes.length > 0) {
                absentsCheckboxes.forEach(checkbox => {
                    checkbox.addEventListener('change', function() {
                        if (this.checked) {
                            const retardCheckbox = document.getElementById('retard_' + this.value);
                            if (retardCheckbox) {
                                retardCheckbox.checked = false;
                            }
                        }
                        updateCounts();
                    });
                });
                
                retardsCheckboxes.forEach(checkbox => {
                    checkbox.addEventListener('change', function() {
                        if (this.checked) {
                            const absentCheckbox = document.getElementById('absent_' + this.value);
                            if (absentCheckbox) {
                                absentCheckbox.checked = false;
                            }
                        }
                        updateCounts();
                    });
                });
                
                updateCounts();
            }
        });

        // Animation pour les onglets
        const tabLinks = document.querySelectorAll('.nav-tabs .nav-link');
        tabLinks.forEach(link => {
            link.addEventListener('click', function() {
                tabLinks.forEach(l => l.classList.remove('active'));
                this.classList.add('active');
            });
        });

        // Mettre à jour les notifications toutes les 30 secondes
        function updateNotifications() {
            fetch(window.location.href)
                .then(response => response.text())
                .then(html => {
                    const parser = new DOMParser();
                    const doc = parser.parseFromString(html, 'text/html');
                    
                    const miseBadge = doc.querySelector('a[href="mise_en_demeure.php"] .alert-badge');
                    const radiationBadge = doc.querySelector('a[href="radiation.php"] .alert-badge');
                    const conseilBadge = doc.querySelector('a[href="conseil_discipline.php"] .alert-badge');
                    
                    updateBadge('mise_en_demeure.php', miseBadge);
                    updateBadge('radiation.php', radiationBadge);
                    updateBadge('conseil_discipline.php', conseilBadge);
                })
                .catch(error => console.error('Erreur de mise à jour des notifications:', error));
        }

        function updateBadge(href, newBadge) {
            const currentLink = document.querySelector(`a[href="${href}"]`);
            if (currentLink) {
                const currentBadge = currentLink.querySelector('.alert-badge');
                
                if (newBadge) {
                    if (currentBadge) {
                        currentBadge.textContent = newBadge.textContent;
                    } else {
                        const badge = document.createElement('span');
                        badge.className = 'alert-badge';
                        badge.textContent = newBadge.textContent;
                        currentLink.classList.add('notification-bubble', 'pulse-alert');
                        currentLink.appendChild(badge);
                    }
                } else {
                    if (currentBadge) {
                        currentBadge.remove();
                        currentLink.classList.remove('pulse-alert');
                    }
                }
            }
        }

        setInterval(updateNotifications, 30000);
    </script>
</body>
</html>