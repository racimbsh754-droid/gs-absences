<?php
session_start();
require_once "config/database.php";

$database = new Database();
$db = $database->getConnection();

// Récupérer les spécialités
$query_specialites = "SELECT * FROM specialites ORDER BY nom";
$stmt_specialites = $db->prepare($query_specialites);
$stmt_specialites->execute();

// Variables pour les résultats
$resultats = [];
$periode_type = '';
$date_debut = '';
$date_fin = '';
$specialite_nom = '';
$annee_nom = '';
$stats_generales = [];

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

// Traitement du formulaire
if(isset($_POST['rechercher'])) {
    $specialite_id = $_POST['specialite_id'];
    $annee_id = $_POST['annee_id'];
    $periode_type = $_POST['periode_type'];
    $date_unique = $_POST['date_unique'] ?? '';
    $date_debut = $_POST['date_debut'] ?? '';
    $date_fin = $_POST['date_fin'] ?? '';
    
    // Récupérer les noms pour l'affichage
    $query_spec = "SELECT nom FROM specialites WHERE id = ?";
    $stmt_spec = $db->prepare($query_spec);
    $stmt_spec->execute([$specialite_id]);
    $specialite_nom = $stmt_spec->fetchColumn();
    
    $query_annee = "SELECT nom FROM annees_etude WHERE id = ?";
    $stmt_annee = $db->prepare($query_annee);
    $stmt_annee->execute([$annee_id]);
    $annee_nom = $stmt_annee->fetchColumn();
    
    // Construire la requête selon le type de période
    if($periode_type == 'date_unique' && !empty($date_unique)) {
        // Pour une date unique - Récupérer les étudiants avec leurs absences et retards
        $query = "SELECT 
                    e.id,
                    e.matricule, 
                    e.nom, 
                    e.prenom,
                    COUNT(DISTINCT a.id) as nb_absences,
                    COUNT(DISTINCT r.id) as nb_retards,
                    GROUP_CONCAT(DISTINCT CONCAT(a.date_absence, ' (', p_abs.nom, ')') SEPARATOR '; ') as details_absences,
                    GROUP_CONCAT(DISTINCT CONCAT(r.date_retard, ' (', p_ret.nom, ')') SEPARATOR '; ') as details_retards
                  FROM etudiants e
                  LEFT JOIN absences a ON e.id = a.etudiant_id AND a.date_absence = ?
                  LEFT JOIN periodes p_abs ON a.periode_id = p_abs.id
                  LEFT JOIN retards r ON e.id = r.etudiant_id AND r.date_retard = ?
                  LEFT JOIN periodes p_ret ON r.periode_id = p_ret.id
                  WHERE e.specialite_id = ? 
                  AND e.annee_etude_id = ?
                  AND e.est_radie = 0
                  GROUP BY e.id
                  ORDER BY e.nom, e.prenom";
        
        $stmt = $db->prepare($query);
        $stmt->execute([$date_unique, $date_unique, $specialite_id, $annee_id]);
        $resultats = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
    } elseif($periode_type == 'periode' && !empty($date_debut) && !empty($date_fin)) {
        // Pour une période - Récupérer les étudiants avec leurs absences et retards
        $query = "SELECT 
                    e.id,
                    e.matricule, 
                    e.nom, 
                    e.prenom,
                    COUNT(DISTINCT a.id) as nb_absences,
                    COUNT(DISTINCT r.id) as nb_retards,
                    GROUP_CONCAT(DISTINCT CONCAT(a.date_absence, ' (', p_abs.nom, ')') SEPARATOR '; ') as details_absences,
                    GROUP_CONCAT(DISTINCT CONCAT(r.date_retard, ' (', p_ret.nom, ')') SEPARATOR '; ') as details_retards
                  FROM etudiants e
                  LEFT JOIN absences a ON e.id = a.etudiant_id AND a.date_absence BETWEEN ? AND ?
                  LEFT JOIN periodes p_abs ON a.periode_id = p_abs.id
                  LEFT JOIN retards r ON e.id = r.etudiant_id AND r.date_retard BETWEEN ? AND ?
                  LEFT JOIN periodes p_ret ON r.periode_id = p_ret.id
                  WHERE e.specialite_id = ? 
                  AND e.annee_etude_id = ?
                  AND e.est_radie = 0
                  GROUP BY e.id
                  ORDER BY e.nom, e.prenom";
        
        $stmt = $db->prepare($query);
        $stmt->execute([$date_debut, $date_fin, $date_debut, $date_fin, $specialite_id, $annee_id]);
        $resultats = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    // Calculer les statistiques générales
    if(!empty($resultats)) {
        $stats_generales = [
            'total_etudiants' => count($resultats),
            'total_absences' => array_sum(array_column($resultats, 'nb_absences')),
            'total_retards' => array_sum(array_column($resultats, 'nb_retards')),
            'etudiants_avec_absences' => count(array_filter($resultats, function($e) { return $e['nb_absences'] > 0; })),
            'etudiants_avec_retards' => count(array_filter($resultats, function($e) { return $e['nb_retards'] > 0; }))
        ];
    }
}

// Fonction pour formater les détails
function formaterDetails($details) {
    if(empty($details)) return 'Aucun';
    
    $items = explode('; ', $details);
    $formatted = '';
    foreach($items as $item) {
        $formatted .= '<span class="badge bg-secondary me-1 mb-1">' . $item . '</span>';
    }
    return $formatted;
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Suivi des Absences et Retards</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        :root {
            --primary-color: #2c3e50;
            --secondary-color: #3498db;
            --success-color: #27ae60;
            --warning-color: #f39c12;
            --danger-color: #e74c3c;
            --info-color: #17a2b8;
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
        
        .stat-card {
            border-left: 4px solid var(--secondary-color);
            transition: all 0.3s ease;
        }
        
        .stat-card:hover {
            transform: scale(1.05);
        }
        
        .student-row {
            border-left: 4px solid transparent;
            transition: all 0.3s ease;
        }
        
        .student-row:hover {
            border-left-color: var(--secondary-color);
            background-color: rgba(52, 152, 219, 0.05);
        }
        
        .btn-details {
            background: linear-gradient(135deg, var(--info-color), #2c9cdb);
            border: none;
            border-radius: 6px;
            padding: 6px 15px;
            font-size: 0.85em;
            transition: all 0.3s ease;
        }
        
        .btn-details:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(23, 162, 184, 0.3);
        }
        
        .badge-absence {
            background: linear-gradient(135deg, var(--danger-color), #c0392b);
            font-size: 0.8em;
            padding: 6px 12px;
        }
        
        .badge-retard {
            background: linear-gradient(135deg, var(--warning-color), #e67e22);
            font-size: 0.8em;
            padding: 6px 12px;
        }
        
        .details-panel {
            background: linear-gradient(135deg, #f8f9fa, #e9ecef);
            border-radius: 8px;
            border-left: 4px solid var(--info-color);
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
        
        .form-control, .form-select {
            border-radius: 8px;
            border: 2px solid #e9ecef;
            padding: 10px 15px;
        }
        
        .form-control:focus, .form-select:focus {
            border-color: var(--secondary-color);
            box-shadow: 0 0 0 0.2rem rgba(52, 152, 219, 0.25);
        }
        
        .btn-primary {
            background: linear-gradient(135deg, var(--secondary-color), #2980b9);
            border: none;
            border-radius: 8px;
            padding: 10px 25px;
            font-weight: 600;
        }
        
        .table-hover tbody tr:hover {
            background-color: rgba(52, 152, 219, 0.1);
        }
        
        .periode-section {
            display: none;
        }
        
        /* Animation pour les détails */
        .details-content {
            max-height: 0;
            overflow: hidden;
            transition: max-height 0.5s ease;
        }
        
        .details-content.show {
            max-height: 500px;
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
    </style>
</head>
<body>
    <div class="container mt-4">
        <div class="row">
            <div class="col-12">
                <div class="text-center mb-4">
                    <h2 class="display-5 fw-bold text-primary">
                        <i class="fas fa-chart-line me-2"></i>Suivi des Absences et Retards
                    </h2>
                    <p class="text-muted">Analyse détaillée des présences étudiantes</p>
                </div>
                
                <!-- Navigation entre les pages -->
                <div class="card mb-4">
                    <div class="card-body text-center">
                        <div class="btn-group" role="group">
                            <a href="gerer_absences.php" class="btn btn-outline-primary nav-btn">
                                <i class="fas fa-clipboard-check me-2"></i>Gérer les Absences
                            </a>
                            <a href="suivi_absences.php" class="btn btn-primary nav-btn active">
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
                                <i class="fas fa-redo me-2"></i>Absences Récurrentes</a>
                                
                            <a href="statistiques.php" class="btn btn-outline-success nav-btn">Statistiques</a>
                        </div>
                    </div>
                </div>
                
                <!-- Formulaire de recherche -->
                <div class="card mb-4">
                    <div class="card-header bg-primary text-white">
                        <h5 class="mb-0"><i class="fas fa-search me-2"></i>Critères de recherche</h5>
                    </div>
                    <div class="card-body">
                        <form method="post" id="formRecherche">
                            <div class="row g-3">
                                <div class="col-md-4">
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
                                
                                <div class="col-md-4">
                                    <label class="form-label fw-bold">Année d'étude</label>
                                    <select class="form-select" name="annee_id" required id="anneeSelect">
                                        <option value="">Choisir une année</option>
                                    </select>
                                </div>
                                
                                <div class="col-md-4">
                                    <label class="form-label fw-bold">Type de période</label>
                                    <select class="form-select" name="periode_type" required id="periodeType">
                                        <option value="">Choisir le type</option>
                                        <option value="date_unique" <?php echo isset($_POST['periode_type']) && $_POST['periode_type'] == 'date_unique' ? 'selected' : ''; ?>>Date unique</option>
                                        <option value="periode" <?php echo isset($_POST['periode_type']) && $_POST['periode_type'] == 'periode' ? 'selected' : ''; ?>>Période (du... au...)</option>
                                    </select>
                                </div>
                            </div>
                            
                            <!-- Section Date Unique -->
                            <div class="row g-3 mt-2 periode-section" id="sectionDateUnique">
                                <div class="col-md-6">
                                    <label class="form-label fw-bold">Date spécifique</label>
                                    <input type="date" class="form-control" name="date_unique" 
                                           value="<?php echo isset($_POST['date_unique']) ? $_POST['date_unique'] : date('Y-m-d'); ?>">
                                </div>
                            </div>
                            
                            <!-- Section Période -->
                            <div class="row g-3 mt-2 periode-section" id="sectionPeriode">
                                <div class="col-md-3">
                                    <label class="form-label fw-bold">Date de début</label>
                                    <input type="date" class="form-control" name="date_debut" 
                                           value="<?php echo isset($_POST['date_debut']) ? $_POST['date_debut'] : date('Y-m-d', strtotime('-7 days')); ?>">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label fw-bold">Date de fin</label>
                                    <input type="date" class="form-control" name="date_fin" 
                                           value="<?php echo isset($_POST['date_fin']) ? $_POST['date_fin'] : date('Y-m-d'); ?>">
                                </div>
                            </div>
                            
                            <div class="mt-4 text-center">
                                <button type="submit" name="rechercher" class="btn btn-primary btn-lg">
                                    <i class="fas fa-search me-2"></i> Rechercher les absences
                                </button>
                                <button type="reset" class="btn btn-outline-secondary btn-lg">
                                    <i class="fas fa-undo me-2"></i> Réinitialiser
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
                
                <!-- Résultats et statistiques -->
                <?php if(isset($_POST['rechercher']) && !empty($resultats)): ?>
                <div class="card mb-4">
                    <div class="card-header bg-success text-white">
                        <h5 class="mb-0">
                            <i class="fas fa-chart-bar me-2"></i> 
                            Résultats pour <?php echo $specialite_nom . ' - ' . $annee_nom; ?>
                            <?php if($periode_type == 'date_unique'): ?>
                                - Le <?php echo date('d/m/Y', strtotime($date_unique)); ?>
                            <?php else: ?>
                                - Du <?php echo date('d/m/Y', strtotime($date_debut)); ?> au <?php echo date('d/m/Y', strtotime($date_fin)); ?>
                            <?php endif; ?>
                            <span class="badge bg-light text-dark float-end fs-6"><?php echo count($resultats); ?> étudiant(s)</span>
                        </h5>
                    </div>
                    <div class="card-body">
                        <!-- Statistiques générales -->
                        <div class="row mb-4">
                            <div class="col-md-2">
                                <div class="card stat-card">
                                    <div class="card-body text-center">
                                        <h3 class="text-primary"><?php echo $stats_generales['total_etudiants']; ?></h3>
                                        <p class="mb-0">Total étudiants</p>
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-2">
                                <div class="card stat-card">
                                    <div class="card-body text-center">
                                        <h3 class="text-danger"><?php echo $stats_generales['total_absences']; ?></h3>
                                        <p class="mb-0">Total absences</p>
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-2">
                                <div class="card stat-card">
                                    <div class="card-body text-center">
                                        <h3 class="text-warning"><?php echo $stats_generales['total_retards']; ?></h3>
                                        <p class="mb-0">Total retards</p>
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-3">
                                <div class="card stat-card">
                                    <div class="card-body text-center">
                                        <h3 class="text-info"><?php echo $stats_generales['etudiants_avec_absences']; ?></h3>
                                        <p class="mb-0">Étudiants absents</p>
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-3">
                                <div class="card stat-card">
                                    <div class="card-body text-center">
                                        <h3 class="text-secondary"><?php echo $stats_generales['etudiants_avec_retards']; ?></h3>
                                        <p class="mb-0">Étudiants en retard</p>
                                    </div>
                                </div>
                            </div>
                        </div>
                        
                        <!-- Tableau des étudiants -->
                        <div class="table-responsive">
                            <table class="table table-hover">
                                <thead class="table-light">
                                    <tr>
                                        <th>ID</th>
                                        <th>Matricule</th>
                                        <th>Nom et Prénom</th>
                                        <th class="text-center">Absences</th>
                                        <th class="text-center">Retards</th>
                                        <th class="text-center">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach($resultats as $index => $etudiant): ?>
                                    <tr class="student-row">
                                        <td class="fw-bold"><?php echo $index + 1; ?></td>
                                        <td><code><?php echo $etudiant['matricule']; ?></code></td>
                                        <td>
                                            <strong><?php echo $etudiant['nom'] . ' ' . $etudiant['prenom']; ?></strong>
                                        </td>
                                        <td class="text-center">
                                            <?php if($etudiant['nb_absences'] > 0): ?>
                                                <span class="badge badge-absence">
                                                    <i class="fas fa-user-times me-1"></i><?php echo $etudiant['nb_absences']; ?>
                                                </span>
                                            <?php else: ?>
                                                <span class="badge bg-success">Aucune</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-center">
                                            <?php if($etudiant['nb_retards'] > 0): ?>
                                                <span class="badge badge-retard">
                                                    <i class="fas fa-clock me-1"></i><?php echo $etudiant['nb_retards']; ?>
                                                </span>
                                            <?php else: ?>
                                                <span class="badge bg-success">Aucun</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-center">
                                            <button class="btn btn-details" onclick="toggleDetails(<?php echo $index; ?>)">
                                                <i class="fas fa-eye me-1"></i>Détails
                                            </button>
                                        </td>
                                    </tr>
                                    <!-- Panneau de détails -->
                                    <tr id="details-<?php echo $index; ?>">
                                        <td colspan="6" class="p-0">
                                            <div class="details-content" id="details-content-<?php echo $index; ?>">
                                                <div class="p-3 details-panel">
                                                    <div class="row">
                                                        <div class="col-md-6">
                                                            <h6 class="fw-bold text-primary">
                                                                <i class="fas fa-user-times me-2"></i>Détails des Absences
                                                            </h6>
                                                            <div class="mt-2">
                                                                <?php echo formaterDetails($etudiant['details_absences']); ?>
                                                            </div>
                                                        </div>
                                                        <div class="col-md-6">
                                                            <h6 class="fw-bold text-warning">
                                                                <i class="fas fa-clock me-2"></i>Détails des Retards
                                                            </h6>
                                                            <div class="mt-2">
                                                                <?php echo formaterDetails($etudiant['details_retards']); ?>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        
                        <!-- Bouton d'export -->
                        <div class="mt-4 text-center">
                            <button class="btn btn-success btn-lg" onclick="exportToExcel()">
                                <i class="fas fa-file-excel me-2"></i> Exporter en Excel
                            </button>
                        </div>
                    </div>
                </div>
                
                <?php elseif(isset($_POST['rechercher']) && empty($resultats)): ?>
                <div class="alert alert-info text-center">
                    <i class="fas fa-info-circle fa-2x mb-3"></i> 
                    <h5>Aucune donnée trouvée pour les critères sélectionnés.</h5>
                    <p class="mb-0">Veuillez ajuster vos critères de recherche.</p>
                </div>
                <?php endif; ?>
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

        // Gérer l'affichage des sections de période
        document.getElementById('periodeType').addEventListener('change', function() {
            const type = this.value;
            
            document.querySelectorAll('.periode-section').forEach(section => {
                section.style.display = 'none';
            });
            
            if (type === 'date_unique') {
                document.getElementById('sectionDateUnique').style.display = 'flex';
            } else if (type === 'periode') {
                document.getElementById('sectionPeriode').style.display = 'flex';
            }
        });

        // Fonction pour afficher/masquer les détails
        function toggleDetails(index) {
            const detailsContent = document.getElementById('details-content-' + index);
            const button = event.target.closest('button');
            
            if (detailsContent.classList.contains('show')) {
                detailsContent.classList.remove('show');
                button.innerHTML = '<i class="fas fa-eye me-1"></i>Détails';
            } else {
                // Fermer tous les autres détails ouverts
                document.querySelectorAll('.details-content.show').forEach(content => {
                    content.classList.remove('show');
                });
                
                detailsContent.classList.add('show');
                button.innerHTML = '<i class="fas fa-eye-slash me-1"></i>Masquer';
                
                // Scroll vers les détails
                detailsContent.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            }
        }

        // Initialiser l'affichage au chargement
        document.addEventListener('DOMContentLoaded', function() {
            // Initialiser les années si une spécialité est déjà sélectionnée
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
            
            // Initialiser les sections de période
            const periodeType = document.getElementById('periodeType');
            if (periodeType.value) {
                periodeType.dispatchEvent(new Event('change'));
            }
        });

        // Fonction d'export Excel
        function exportToExcel() {
            const table = document.querySelector('table');
            const html = table.outerHTML;
            const url = 'data:application/vnd.ms-excel;charset=utf-8,' + encodeURIComponent(html);
            const link = document.createElement('a');
            link.download = 'suivi_absences_' + new Date().toISOString().split('T')[0] + '.xls';
            link.href = url;
            link.click();
        }

        // Mettre à jour les notifications toutes les 30 secondes
        function updateNotifications() {
            fetch(window.location.href)
                .then(response => response.text())
                .then(html => {
                    const parser = new DOMParser();
                    const doc = parser.parseFromString(html, 'text/html');
                    
                    // Mettre à jour les badges de notification
                    const miseBadge = doc.querySelector('a[href="mise_en_demeure.php"] .alert-badge');
                    const radiationBadge = doc.querySelector('a[href="radiation.php"] .alert-badge');
                    const conseilBadge = doc.querySelector('a[href="conseil_discipline.php"] .alert-badge');
                    
                    // Mettre à jour les badges dans la page actuelle
                    updateBadge('mise_en_demeure.php', miseBadge);
                    updateBadge('radiation.php', radiationBadge);
                    updateBadge('conseil_discipline.php', conseilBadge);
                })
                .catch(error => console.error('Erreur de mise à jour des notifications:', error));
        }

        function updateBadge(href, newBadge) {
            const currentLink = document.querySelector(`a[href="${href}"]`);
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

        // Mettre à jour les notifications toutes les 30 secondes
        setInterval(updateNotifications, 30000);
    </script>
</body>
</html>