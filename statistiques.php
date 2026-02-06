<?php
session_start();
require_once "config/database.php";

$database = new Database();
$db = $database->getConnection();

// Récupérer la liste des spécialités et années
function getSpecialites($db) {
    $query = "SELECT id, nom FROM specialites ORDER BY nom";
    $stmt = $db->prepare($query);
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function getAnneesEtude($db) {
    $query = "SELECT id, nom FROM annees_etude ORDER BY id";
    $stmt = $db->prepare($query);
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Récupérer les filtres depuis le formulaire
$specialite_id = $_POST['specialite_id'] ?? 'all';
$annee_etude_id = $_POST['annee_etude_id'] ?? 'all';
$periode_debut = $_POST['periode_debut'] ?? '';
$periode_fin = $_POST['periode_fin'] ?? '';

// Construire la clause WHERE dynamique
$where_conditions = ["e.est_radie = 0"];
$params = [];

if ($specialite_id !== 'all') {
    $where_conditions[] = "e.specialite_id = ?";
    $params[] = $specialite_id;
}

if ($annee_etude_id !== 'all') {
    $where_conditions[] = "e.annee_etude_id = ?";
    $params[] = $annee_etude_id;
}

if (!empty($periode_debut)) {
    $where_conditions[] = "a.date_absence >= ?";
    $params[] = $periode_debut;
}

if (!empty($periode_fin)) {
    $where_conditions[] = "a.date_absence <= ?";
    $params[] = $periode_fin;
}

$where_clause = implode(" AND ", $where_conditions);

// Récupérer les statistiques par spécialité et année avec filtres
function getStatsBySpecialiteAnnee($db, $where_clause, $params) {
    $query = "
        SELECT 
            s.nom as specialite,
            ae.nom as annee_etude,
            COUNT(a.id) as nb_absences,
            SUM(CASE WHEN a.est_justifie = 1 THEN 1 ELSE 0 END) as absences_justifiees,
            SUM(CASE WHEN a.est_justifie = 0 THEN 1 ELSE 0 END) as absences_non_justifiees,
            COUNT(DISTINCT a.etudiant_id) as etudiants_concernes
        FROM absences a
        JOIN etudiants e ON a.etudiant_id = e.id
        JOIN specialites s ON e.specialite_id = s.id
        JOIN annees_etude ae ON e.annee_etude_id = ae.id
        WHERE $where_clause
        GROUP BY s.nom, ae.nom
        ORDER BY s.nom, ae.nom
    ";
    
    $stmt = $db->prepare($query);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Récupérer les statistiques par mois avec filtres
function getStatsByMonth($db, $where_clause, $params) {
    $query = "
        SELECT 
            YEAR(a.date_absence) as annee,
            MONTH(a.date_absence) as mois,
            COUNT(a.id) as nb_absences,
            SUM(CASE WHEN a.est_justifie = 1 THEN 1 ELSE 0 END) as absences_justifiees,
            SUM(CASE WHEN a.est_justifie = 0 THEN 1 ELSE 0 END) as absences_non_justifiees
        FROM absences a
        JOIN etudiants e ON a.etudiant_id = e.id
        WHERE $where_clause
        GROUP BY YEAR(a.date_absence), MONTH(a.date_absence)
        ORDER BY annee DESC, mois DESC
        LIMIT 12
    ";
    
    $stmt = $db->prepare($query);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Récupérer les statistiques par jour de la semaine avec filtres
function getStatsByDay($db, $where_clause, $params) {
    $query = "
        SELECT 
            DAYNAME(a.date_absence) as jour,
            COUNT(a.id) as nb_absences,
            SUM(CASE WHEN a.est_justifie = 1 THEN 1 ELSE 0 END) as absences_justifiees,
            SUM(CASE WHEN a.est_justifie = 0 THEN 1 ELSE 0 END) as absences_non_justifiees
        FROM absences a
        JOIN etudiants e ON a.etudiant_id = e.id
        WHERE $where_clause
        GROUP BY DAYNAME(a.date_absence), DAYOFWEEK(a.date_absence)
        ORDER BY DAYOFWEEK(a.date_absence)
    ";
    
    $stmt = $db->prepare($query);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Récupérer le top 10 des étudiants avec le plus d'absences avec filtres
function getTopStudentsAbsences($db, $where_clause, $params) {
    $query = "
        SELECT 
            e.matricule,
            e.nom,
            e.prenom,
            s.nom as specialite,
            ae.nom as annee_etude,
            COUNT(a.id) as total_absences,
            SUM(CASE WHEN a.est_justifie = 1 THEN 1 ELSE 0 END) as absences_justifiees,
            SUM(CASE WHEN a.est_justifie = 0 THEN 1 ELSE 0 END) as absences_non_justifiees
        FROM etudiants e
        JOIN absences a ON e.id = a.etudiant_id
        JOIN specialites s ON e.specialite_id = s.id
        JOIN annees_etude ae ON e.annee_etude_id = ae.id
        WHERE $where_clause
        GROUP BY e.id
        ORDER BY total_absences DESC
        LIMIT 10
    ";
    
    $stmt = $db->prepare($query);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Récupérer les données
$specialites = getSpecialites($db);
$annees_etude = getAnneesEtude($db);
$stats_specialite_annee = getStatsBySpecialiteAnnee($db, $where_clause, $params);
$stats_mois = getStatsByMonth($db, $where_clause, $params);
$stats_jour = getStatsByDay($db, $where_clause, $params);
$top_etudiants = getTopStudentsAbsences($db, $where_clause, $params);

// Préparer les données pour les graphiques JavaScript
$chart_specialite_labels = [];
$chart_specialite_data = [];
$chart_specialite_justifie = [];
$chart_specialite_non_justifie = [];

foreach ($stats_specialite_annee as $stat) {
    $label = $stat['specialite'] . ' - ' . $stat['annee_etude'];
    $chart_specialite_labels[] = $label;
    $chart_specialite_data[] = $stat['nb_absences'];
    $chart_specialite_justifie[] = $stat['absences_justifiees'];
    $chart_specialite_non_justifie[] = $stat['absences_non_justifiees'];
}

$chart_mois_labels = [];
$chart_mois_data = [];
$chart_mois_justifie = [];
$chart_mois_non_justifie = [];

foreach ($stats_mois as $stat) {
    $mois_nom = DateTime::createFromFormat('!m', $stat['mois'])->format('F');
    $label = $mois_nom . ' ' . $stat['annee'];
    $chart_mois_labels[] = $label;
    $chart_mois_data[] = $stat['nb_absences'];
    $chart_mois_justifie[] = $stat['absences_justifiees'];
    $chart_mois_non_justifie[] = $stat['absences_non_justifiees'];
}

$chart_jour_labels = [];
$chart_jour_data = [];
$jours_fr = [
    'Monday' => 'Lundi',
    'Tuesday' => 'Mardi',
    'Wednesday' => 'Mercredi',
    'Thursday' => 'Jeudi',
    'Friday' => 'Vendredi',
    'Saturday' => 'Samedi',
    'Sunday' => 'Dimanche'
];

foreach ($stats_jour as $stat) {
    $jour_fr = $jours_fr[$stat['jour']] ?? $stat['jour'];
    $chart_jour_labels[] = $jour_fr;
    $chart_jour_data[] = $stat['nb_absences'];
}

// Générer le titre des graphiques basé sur les filtres
$filtre_titre = "";
if ($specialite_id !== 'all') {
    $specialite_nom = array_column($specialites, 'nom', 'id')[$specialite_id] ?? '';
    $filtre_titre .= " - " . $specialite_nom;
}
if ($annee_etude_id !== 'all') {
    $annee_nom = array_column($annees_etude, 'nom', 'id')[$annee_etude_id] ?? '';
    $filtre_titre .= " " . $annee_nom;
}
if (!empty($periode_debut) && !empty($periode_fin)) {
    $filtre_titre .= " (" . date('d/m/Y', strtotime($periode_debut)) . " au " . date('d/m/Y', strtotime($periode_fin)) . ")";
}
?>

<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Statistiques des Absences</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style>
        :root {
            --primary-color: #2c3e50;
            --secondary-color: #3498db;
            --success-color: #27ae60;
            --warning-color: #f39c12;
            --danger-color: #e74c3c;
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
            transition: transform 0.3s ease;
        }
        
        .card:hover {
            transform: translateY(-5px);
        }
        
        .stat-card {
            background: linear-gradient(135deg, #667eea, #764ba2);
            color: white;
            text-align: center;
            padding: 20px;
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
        
        .nav-btn {
            border-radius: 8px;
            margin: 0 2px;
            padding: 10px 20px;
            font-weight: 500;
        }
        
        .chart-container {
            position: relative;
            height: 300px;
            width: 100%;
        }
        
        .table-hover tbody tr:hover {
            background-color: rgba(52, 152, 219, 0.1);
        }
        
        .badge-stat {
            font-size: 0.8em;
            padding: 6px 10px;
        }
        
        .filter-card {
            background: linear-gradient(135deg, #f8f9fa, #e9ecef);
        }
        
        .btn-apply {
            background: linear-gradient(135deg, #3498db, #2980b9);
            border: none;
            color: white;
            padding: 8px 25px;
            border-radius: 8px;
        }
        
        .btn-reset {
            background: linear-gradient(135deg, #95a5a6, #7f8c8d);
            border: none;
            color: white;
            padding: 8px 25px;
            border-radius: 8px;
        }
    </style>
</head>
<body>
    <div class="container mt-4">
        <div class="row">
            <div class="col-12">
                <div class="text-center mb-4">
                    <h2 class="display-5 fw-bold text-dark">
                        <i class="fas fa-chart-bar me-2"></i>Statistiques des Absences
                    </h2>
                    <p class="text-muted">Analyse détaillée avec filtres personnalisés</p>
                </div>

                <!-- Navigation -->
                <div class="card mb-4">
                    <div class="card-body text-center">
                        <div class="btn-group" role="group">
                            <a href="gerer_absences.php" class="btn btn-outline-primary nav-btn">Gérer les Absences</a>
                            <a href="suivi_absences.php" class="btn btn-outline-primary nav-btn">Suivi des Absences</a>
                            
                            <a href="mise_en_demeure.php" class="btn btn-outline-warning nav-btn">Mise en Demeure</a>
                            <a href="radiation.php" class="btn btn-outline-danger nav-btn">Radiation</a>
                            <a href="conseil_discipline.php" class="btn btn-outline-dark nav-btn">Conseil de Discipline</a>
                            <a href="absences_justifier.php" class="btn btn-outline-info nav-btn">Absences à Justifier</a>
                            <a href="consulter_justifications.php" class="btn btn-success nav-btn active">
                                <i class="fas fa-file-alt me-2"></i>Consulter Justifications
                            </a>
                            <a href="absences_recurrentes.php" class="btn btn-warning nav-btn active">
                                <i class="fas fa-redo me-2"></i>Absences Récurrentes</a>
                            <a href="statistiques.php" class="btn btn-primary nav-btn active">Statistiques</a>
                        </div>
                    </div>
                </div>

                <!-- Formulaire de filtres -->
                <div class="card filter-card mb-4">
                    <div class="card-header bg-dark text-white">
                        <h5 class="mb-0">
                            <i class="fas fa-filter me-2"></i>
                            Filtres de Statistiques
                        </h5>
                    </div>
                    <div class="card-body">
                        <form method="POST" id="filterForm">
                            <div class="row g-3">
                                <div class="col-md-3">
                                    <label for="specialite_id" class="form-label">Spécialité</label>
                                    <select class="form-select" id="specialite_id" name="specialite_id">
                                        <option value="all">Toutes les spécialités</option>
                                        <?php foreach($specialites as $specialite): ?>
                                            <option value="<?php echo $specialite['id']; ?>" 
                                                <?php echo $specialite_id == $specialite['id'] ? 'selected' : ''; ?>>
                                                <?php echo $specialite['nom']; ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-3">
                                    <label for="annee_etude_id" class="form-label">Année d'étude</label>
                                    <select class="form-select" id="annee_etude_id" name="annee_etude_id">
                                        <option value="all">Toutes les années</option>
                                        <?php foreach($annees_etude as $annee): ?>
                                            <option value="<?php echo $annee['id']; ?>" 
                                                <?php echo $annee_etude_id == $annee['id'] ? 'selected' : ''; ?>>
                                                <?php echo $annee['nom']; ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-3">
                                    <label for="periode_debut" class="form-label">Période du</label>
                                    <input type="date" class="form-control" id="periode_debut" name="periode_debut" 
                                           value="<?php echo $periode_debut; ?>">
                                </div>
                                <div class="col-md-3">
                                    <label for="periode_fin" class="form-label">Période au</label>
                                    <input type="date" class="form-control" id="periode_fin" name="periode_fin" 
                                           value="<?php echo $periode_fin; ?>">
                                </div>
                            </div>
                            <div class="row mt-3">
                                <div class="col-12 text-center">
                                    <button type="submit" class="btn-apply me-2">
                                        <i class="fas fa-chart-bar me-1"></i>Appliquer les Filtres
                                    </button>
                                    <button type="button" class="btn-reset" onclick="resetFilters()">
                                        <i class="fas fa-redo me-1"></i>Réinitialiser
                                    </button>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Cartes de statistiques globales -->
                <div class="row mb-4">
                    <div class="col-md-3">
                        <div class="card stat-card">
                            <div class="card-body">
                                <div class="stat-number">
                                    <?php 
                                        $total_absences = array_sum(array_column($stats_specialite_annee, 'nb_absences'));
                                        echo $total_absences;
                                    ?>
                                </div>
                                <div class="stat-label">Total Absences</div>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="card stat-card" style="background: linear-gradient(135deg, #27ae60, #2ecc71);">
                            <div class="card-body">
                                <div class="stat-number">
                                    <?php 
                                        $total_justifie = array_sum(array_column($stats_specialite_annee, 'absences_justifiees'));
                                        echo $total_justifie;
                                    ?>
                                </div>
                                <div class="stat-label">Absences Justifiées</div>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="card stat-card" style="background: linear-gradient(135deg, #e74c3c, #c0392b);">
                            <div class="card-body">
                                <div class="stat-number">
                                    <?php 
                                        $total_non_justifie = array_sum(array_column($stats_specialite_annee, 'absences_non_justifiees'));
                                        echo $total_non_justifie;
                                    ?>
                                </div>
                                <div class="stat-label">Absences Non Justifiées</div>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="card stat-card" style="background: linear-gradient(135deg, #f39c12, #e67e22);">
                            <div class="card-body">
                                <div class="stat-number">
                                    <?php 
                                        $total_etudiants = count(array_unique(array_column($stats_specialite_annee, 'etudiants_concernes')));
                                        echo $total_etudiants;
                                    ?>
                                </div>
                                <div class="stat-label">Étudiants Concernés</div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Graphique par spécialité et année -->
                <div class="card">
                    <div class="card-header bg-primary text-white">
                        <h5 class="mb-0">
                            <i class="fas fa-chart-bar me-2"></i>
                            Absences par Spécialité et Année d'étude<?php echo $filtre_titre; ?>
                        </h5>
                    </div>
                    <div class="card-body">
                        <div class="chart-container">
                            <canvas id="chartSpecialiteAnnee"></canvas>
                        </div>
                    </div>
                </div>

                <!-- Graphique par mois -->
                <div class="card">
                    <div class="card-header bg-success text-white">
                        <h5 class="mb-0">
                            <i class="fas fa-chart-line me-2"></i>
                            Évolution des Absences par Mois<?php echo $filtre_titre; ?>
                        </h5>
                    </div>
                    <div class="card-body">
                        <div class="chart-container">
                            <canvas id="chartMois"></canvas>
                        </div>
                    </div>
                </div>

                <!-- Graphique par jour de la semaine -->
                <div class="card">
                    <div class="card-header bg-warning text-dark">
                        <h5 class="mb-0">
                            <i class="fas fa-calendar-alt me-2"></i>
                            Répartition des Absences par Jour de la Semaine<?php echo $filtre_titre; ?>
                        </h5>
                    </div>
                    <div class="card-body">
                        <div class="chart-container">
                            <canvas id="chartJour"></canvas>
                        </div>
                    </div>
                </div>

                <!-- Top 10 des étudiants avec le plus d'absences -->
                <div class="card">
                    <div class="card-header bg-danger text-white">
                        <h5 class="mb-0">
                            <i class="fas fa-list-ol me-2"></i>
                            Top 10 des Étudiants avec le Plus d'Absences<?php echo $filtre_titre; ?>
                        </h5>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-hover">
                                <thead class="table-light">
                                    <tr>
                                        <th>#</th>
                                        <th>Étudiant</th>
                                        <th>Spécialité</th>
                                        <th>Total Absences</th>
                                        <th>Justifiées</th>
                                        <th>Non Justifiées</th>
                                        <th>Taux Non Justifiées</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach($top_etudiants as $index => $etudiant): ?>
                                    <tr>
                                        <td class="fw-bold"><?php echo $index + 1; ?></td>
                                        <td>
                                            <strong><?php echo $etudiant['nom'] . ' ' . $etudiant['prenom']; ?></strong>
                                            <br><small class="text-muted"><?php echo $etudiant['matricule']; ?></small>
                                        </td>
                                        <td><?php echo $etudiant['specialite'] . ' - ' . $etudiant['annee_etude']; ?></td>
                                        <td>
                                            <span class="badge badge-stat bg-dark"><?php echo $etudiant['total_absences']; ?></span>
                                        </td>
                                        <td>
                                            <span class="badge badge-stat bg-success"><?php echo $etudiant['absences_justifiees']; ?></span>
                                        </td>
                                        <td>
                                            <span class="badge badge-stat bg-danger"><?php echo $etudiant['absences_non_justifiees']; ?></span>
                                        </td>
                                        <td>
                                            <?php 
                                                $taux = $etudiant['total_absences'] > 0 ? 
                                                    round(($etudiant['absences_non_justifiees'] / $etudiant['total_absences']) * 100, 1) : 0;
                                                $color = $taux > 50 ? 'danger' : ($taux > 25 ? 'warning' : 'success');
                                            ?>
                                            <span class="badge badge-stat bg-<?php echo $color; ?>">
                                                <?php echo $taux; ?>%
                                            </span>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script>
        // Données pour les graphiques
        const specialiteData = {
            labels: <?php echo json_encode($chart_specialite_labels); ?>,
            datasets: [{
                label: 'Absences Total',
                data: <?php echo json_encode($chart_specialite_data); ?>,
                backgroundColor: '#3498db',
                borderColor: '#2980b9',
                borderWidth: 2
            }, {
                label: 'Absences Justifiées',
                data: <?php echo json_encode($chart_specialite_justifie); ?>,
                backgroundColor: '#27ae60',
                borderColor: '#219a52',
                borderWidth: 2
            }, {
                label: 'Absences Non Justifiées',
                data: <?php echo json_encode($chart_specialite_non_justifie); ?>,
                backgroundColor: '#e74c3c',
                borderColor: '#c0392b',
                borderWidth: 2
            }]
        };

        const moisData = {
            labels: <?php echo json_encode($chart_mois_labels); ?>,
            datasets: [{
                label: 'Total Absences',
                data: <?php echo json_encode($chart_mois_data); ?>,
                borderColor: '#27ae60',
                backgroundColor: 'rgba(39, 174, 96, 0.1)',
                borderWidth: 3,
                fill: true,
                tension: 0.4
            }, {
                label: 'Absences Non Justifiées',
                data: <?php echo json_encode($chart_mois_non_justifie); ?>,
                borderColor: '#e74c3c',
                backgroundColor: 'rgba(231, 76, 60, 0.1)',
                borderWidth: 2,
                fill: true,
                tension: 0.4
            }]
        };

        const jourData = {
            labels: <?php echo json_encode($chart_jour_labels); ?>,
            datasets: [{
                label: 'Absences par Jour',
                data: <?php echo json_encode($chart_jour_data); ?>,
                backgroundColor: [
                    '#3498db', '#2ecc71', '#e74c3c', '#f39c12', 
                    '#9b59b6', '#1abc9c', '#34495e'
                ],
                borderWidth: 2
            }]
        };

        // Initialisation des graphiques
        document.addEventListener('DOMContentLoaded', function() {
            // Graphique par spécialité et année (Barre)
            new Chart(document.getElementById('chartSpecialiteAnnee'), {
                type: 'bar',
                data: specialiteData,
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: {
                        y: {
                            beginAtZero: true,
                            title: {
                                display: true,
                                text: 'Nombre d\'absences'
                            }
                        },
                        x: {
                            ticks: {
                                maxRotation: 45,
                                minRotation: 45
                            }
                        }
                    },
                    plugins: {
                        legend: {
                            position: 'top',
                        },
                        title: {
                            display: true,
                            text: 'Répartition des absences par spécialité et année'
                        }
                    }
                }
            });

            // Graphique par mois (Ligne)
            new Chart(document.getElementById('chartMois'), {
                type: 'line',
                data: moisData,
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: {
                        y: {
                            beginAtZero: true,
                            title: {
                                display: true,
                                text: 'Nombre d\'absences'
                            }
                        }
                    },
                    plugins: {
                        legend: {
                            position: 'top',
                        },
                        title: {
                            display: true,
                            text: 'Évolution mensuelle des absences'
                        }
                    }
                }
            });

            // Graphique par jour (Doughnut)
            new Chart(document.getElementById('chartJour'), {
                type: 'doughnut',
                data: jourData,
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: {
                            position: 'bottom',
                        },
                        title: {
                            display: true,
                            text: 'Répartition des absences par jour de la semaine'
                        }
                    }
                }
            });
        });

        // Fonction pour réinitialiser les filtres
        function resetFilters() {
            document.getElementById('specialite_id').value = 'all';
            document.getElementById('annee_etude_id').value = 'all';
            document.getElementById('periode_debut').value = '';
            document.getElementById('periode_fin').value = '';
            document.getElementById('filterForm').submit();
        }

        // Validation des dates
        document.getElementById('periode_debut').addEventListener('change', function() {
            const fin = document.getElementById('periode_fin');
            if (this.value && fin.value && this.value > fin.value) {
                fin.value = this.value;
            }
        });

        document.getElementById('periode_fin').addEventListener('change', function() {
            const debut = document.getElementById('periode_debut');
            if (this.value && debut.value && this.value < debut.value) {
                debut.value = this.value;
            }
        });
    </script>
</body>
</html>