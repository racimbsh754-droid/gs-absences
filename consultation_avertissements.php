<?php
session_start();
require_once "config/database.php";

$database = new Database();
$db = $database->getConnection();

// Récupérer le terme de recherche
$search_term = isset($_GET['search']) ? $_GET['search'] : '';

// Requête pour récupérer les étudiants ayant reçu des avertissements
$query = "
    SELECT 
        e.id,
        e.matricule,
        e.nom,
        e.prenom,
        e.email,
        s.nom as specialite_nom,
        an.nom as annee_nom,
        ea.type,
        ea.date_envoi,
        COUNT(DISTINCT ab.id) as total_absences
    FROM etudiants e
    JOIN envois_avertissement ea ON e.id = ea.etudiant_id
    LEFT JOIN specialites s ON e.specialite_id = s.id
    LEFT JOIN annees_etude an ON e.annee_etude_id = an.id
    LEFT JOIN absences ab ON e.id = ab.etudiant_id AND ab.est_justifie = 0
    WHERE e.est_radie = 0
";

if (!empty($search_term)) {
    $query .= " AND (e.nom LIKE ? OR e.prenom LIKE ? OR e.matricule LIKE ?)";
}

$query .= " GROUP BY e.id, e.matricule, e.nom, e.prenom, e.email, s.nom, an.nom, ea.type, ea.date_envoi
            ORDER BY ea.date_envoi DESC";

$stmt = $db->prepare($query);

if (!empty($search_term)) {
    $search_param = "%$search_term%";
    $stmt->execute([$search_param, $search_param, $search_param]);
} else {
    $stmt->execute();
}

$etudiants_avertis = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>

<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Consultation des Avertissements</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        .student-card {
            border-left: 4px solid;
            transition: all 0.3s ease;
        }
        
        .student-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 15px rgba(0,0,0,0.1);
        }
        
        .avertissement { border-left-color: #e74c3c; }
        .convocation { border-left-color: #dc3545; }
        
        .student-avatar {
            width: 50px;
            height: 50px;
            background: linear-gradient(135deg, #667eea, #764ba2);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-weight: bold;
            font-size: 16px;
        }
        
        .search-box {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            border-radius: 10px;
            padding: 30px;
            color: white;
            margin-bottom: 30px;
        }
    </style>
</head>
<body>
    <div class="container mt-4">
        <div class="row">
            <div class="col-12">
                <div class="text-center mb-4">
                    <h2 class="display-5 fw-bold text-primary">
                        <i class="fas fa-search me-2"></i>Consultation des Avertissements
                    </h2>
                    <p class="text-muted">Historique des avertissements et convocations envoyés</p>
                </div>

                <!-- Navigation -->
                <div class="card mb-4">
                    <div class="card-body text-center">
                        <div class="btn-group" role="group">
                            <a href="gerer_absences.php" class="btn btn-outline-primary nav-btn">
                                <i class="fas fa-clipboard-check me-2"></i>Gérer les Absences
                            </a>
                            <a href="absences_recurrentes.php" class="btn btn-outline-warning nav-btn">
                                <i class="fas fa-redo me-2"></i>Absences Récurrentes
                            </a>
                            <a href="consultation_avertissements.php" class="btn btn-primary nav-btn active">
                                <i class="fas fa-search me-2"></i>Consultation
                            </a>
                            <a href="statistiques.php" class="btn btn-outline-success nav-btn">Statistiques</a>
                        </div>
                    </div>
                </div>

                <!-- Recherche -->
                <div class="search-box">
                    <div class="row">
                        <div class="col-md-8 mx-auto">
                            <h4 class="text-center mb-3">
                                <i class="fas fa-search me-2"></i>Rechercher un étudiant
                            </h4>
                            <form method="GET" class="d-flex">
                                <input type="text" 
                                       name="search" 
                                       class="form-control me-2" 
                                       placeholder="Nom, prénom ou matricule de l'étudiant..."
                                       value="<?php echo htmlspecialchars($search_term); ?>">
                                <button type="submit" class="btn btn-light">
                                    <i class="fas fa-search me-1"></i> Rechercher
                                </button>
                            </form>
                            <?php if(!empty($search_term)): ?>
                            <div class="text-center mt-2">
                                <a href="consultation_avertissements.php" class="text-white">
                                    <i class="fas fa-times me-1"></i> Effacer la recherche
                                </a>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Résultats -->
                <div class="card">
                    <div class="card-header bg-primary text-white">
                        <h5 class="mb-0">
                            <i class="fas fa-list me-2"></i>
                            Étudiants ayant reçu des avertissements
                            <?php if(count($etudiants_avertis) > 0): ?>
                            <span class="badge bg-light text-primary float-end"><?php echo count($etudiants_avertis); ?> étudiant(s)</span>
                            <?php endif; ?>
                        </h5>
                    </div>
                    <div class="card-body">
                        <?php if(!empty($etudiants_avertis)): ?>
                            <?php foreach($etudiants_avertis as $etudiant): ?>
                            <?php 
                            $initiales = substr($etudiant['prenom'], 0, 1) . substr($etudiant['nom'], 0, 1);
                            $type_class = $etudiant['type'] == 'convocation_absence_recurrente' ? 'convocation' : 'avertissement';
                            $type_text = $etudiant['type'] == 'convocation_absence_recurrente' ? 'Convocation' : 'Avertissement';
                            $type_icon = $etudiant['type'] == 'convocation_absence_recurrente' ? 'fa-gavel' : 'fa-envelope';
                            $type_color = $etudiant['type'] == 'convocation_absence_recurrente' ? 'danger' : 'warning';
                            ?>
                            <div class="card student-card mb-3 <?php echo $type_class; ?>">
                                <div class="card-body">
                                    <div class="row align-items-center">
                                        <div class="col-md-1 text-center">
                                            <div class="student-avatar">
                                                <?php echo strtoupper($initiales); ?>
                                            </div>
                                        </div>
                                        <div class="col-md-7">
                                            <h6 class="fw-bold mb-1">
                                                <?php echo $etudiant['nom'] . ' ' . $etudiant['prenom']; ?>
                                                <small class="text-muted">(<?php echo $etudiant['matricule']; ?>)</small>
                                            </h6>
                                            <div class="mb-2">
                                                <span class="badge bg-<?php echo $type_color; ?> me-2">
                                                    <i class="fas <?php echo $type_icon; ?> me-1"></i>
                                                    <?php echo $type_text; ?>
                                                </span>
                                                <span class="badge bg-secondary">
                                                    <i class="fas fa-calendar me-1"></i>
                                                    Envoyé le <?php echo date('d/m/Y à H:i', strtotime($etudiant['date_envoi'])); ?>
                                                </span>
                                            </div>
                                            <div class="mb-2">
                                                <small class="text-muted">
                                                    <strong>Spécialité:</strong> <?php echo $etudiant['specialite_nom']; ?> - 
                                                    <strong>Année:</strong> <?php echo $etudiant['annee_nom']; ?>
                                                </small>
                                            </div>
                                            <div>
                                                <small class="text-muted">
                                                    <strong>Email:</strong> <?php echo $etudiant['email']; ?> - 
                                                    <strong>Total absences:</strong> <?php echo $etudiant['total_absences']; ?>
                                                </small>
                                            </div>
                                        </div>
                                        <div class="col-md-4 text-end">
                                            <div class="btn-group-vertical">
                                                <a href="suivi_absences.php?etudiant_id=<?php echo $etudiant['id']; ?>" 
                                                   class="btn btn-outline-primary btn-sm mb-1">
                                                    <i class="fas fa-chart-line me-1"></i> Voir le suivi
                                                </a>
                                                <a href="consulter_justifications.php?etudiant_id=<?php echo $etudiant['id']; ?>" 
                                                   class="btn btn-outline-info btn-sm mb-1">
                                                    <i class="fas fa-file-alt me-1"></i> Voir justifications
                                                </a>
                                                <?php if($etudiant['type'] == 'avertissement_absence_recurrente'): ?>
                                                <a href="absences_recurrentes.php" 
                                                   class="btn btn-outline-warning btn-sm">
                                                    <i class="fas fa-redo me-1"></i> Vérifier récidive
                                                </a>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div class="text-center py-5">
                                <?php if(!empty($search_term)): ?>
                                    <i class="fas fa-search fa-3x text-muted mb-3"></i>
                                    <h5>Aucun résultat trouvé</h5>
                                    <p class="text-muted">
                                        Aucun étudiant ne correspond à votre recherche "<?php echo htmlspecialchars($search_term); ?>"
                                    </p>
                                <?php else: ?>
                                    <i class="fas fa-inbox fa-3x text-muted mb-3"></i>
                                    <h5>Aucun avertissement envoyé</h5>
                                    <p class="text-muted">
                                        Aucun étudiant n'a reçu d'avertissement pour le moment.
                                    </p>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>