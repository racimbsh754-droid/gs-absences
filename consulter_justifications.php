<?php
session_start();
require_once "config/database.php";

$database = new Database();
$db = $database->getConnection();

// Récupérer les spécialités
$query_specialites = "SELECT * FROM specialites ORDER BY nom";
$stmt_specialites = $db->prepare($query_specialites);
$stmt_specialites->execute();

$etudiant_details = null;
$justifications = [];
$specialite_nom = '';
$annee_nom = '';
$etudiants_liste = [];

// Traitement de la recherche d'étudiant
if(isset($_POST['rechercher_etudiant'])) {
    $nom_etudiant = $_POST['nom_etudiant'] ?? '';
    $specialite_id = $_POST['specialite_id'] ?? '';
    $annee_id = $_POST['annee_id'] ?? '';
    
    if(!empty($nom_etudiant)) {
        // Recherche par nom d'étudiant
        $query = "SELECT 
                    e.id, e.matricule, e.nom, e.prenom,
                    s.nom as specialite_nom, a.nom as annee_nom
                  FROM etudiants e
                  LEFT JOIN specialites s ON e.specialite_id = s.id
                  LEFT JOIN annees_etude a ON e.annee_etude_id = a.id
                  WHERE (e.nom LIKE ? OR e.prenom LIKE ?) AND e.est_radie = 0
                  ORDER BY e.nom, e.prenom";
        $stmt = $db->prepare($query);
        $search_term = '%' . $nom_etudiant . '%';
        $stmt->execute([$search_term, $search_term]);
        $etudiants_liste = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
    } elseif(!empty($specialite_id) && !empty($annee_id)) {
        // Récupérer les noms pour l'affichage
        $query_spec = "SELECT nom FROM specialites WHERE id = ?";
        $stmt_spec = $db->prepare($query_spec);
        $stmt_spec->execute([$specialite_id]);
        $specialite_nom = $stmt_spec->fetchColumn();
        
        $query_annee = "SELECT nom FROM annees_etude WHERE id = ?";
        $stmt_annee = $db->prepare($query_annee);
        $stmt_annee->execute([$annee_id]);
        $annee_nom = $stmt_annee->fetchColumn();
        
        // Récupérer tous les étudiants de la spécialité/année
        $query = "SELECT 
                    e.id, e.matricule, e.nom, e.prenom,
                    s.nom as specialite_nom, a.nom as annee_nom
                  FROM etudiants e
                  LEFT JOIN specialites s ON e.specialite_id = s.id
                  LEFT JOIN annees_etude a ON e.annee_etude_id = a.id
                  WHERE e.specialite_id = ? AND e.annee_etude_id = ? AND e.est_radie = 0
                  ORDER BY e.nom, e.prenom";
        $stmt = $db->prepare($query);
        $stmt->execute([$specialite_id, $annee_id]);
        $etudiants_liste = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

// Récupérer les justifications d'un étudiant spécifique
if(isset($_GET['etudiant_id'])) {
    $etudiant_id = $_GET['etudiant_id'];
    
    // Récupérer les détails de l'étudiant
    $query_etudiant = "SELECT 
                        e.id, e.matricule, e.nom, e.prenom,
                        s.nom as specialite_nom, a.nom as annee_nom
                      FROM etudiants e
                      LEFT JOIN specialites s ON e.specialite_id = s.id
                      LEFT JOIN annees_etude a ON e.annee_etude_id = a.id
                      WHERE e.id = ?";
    $stmt_etudiant = $db->prepare($query_etudiant);
    $stmt_etudiant->execute([$etudiant_id]);
    $etudiant_details = $stmt_etudiant->fetch(PDO::FETCH_ASSOC);
    
    // Vérifier si la table absences a les colonnes pour les justifications
    try {
        $query_check_columns = "SHOW COLUMNS FROM absences LIKE 'chemin_justificatif'";
        $stmt_check = $db->prepare($query_check_columns);
        $stmt_check->execute();
        $has_justification_columns = $stmt_check->fetch(PDO::FETCH_ASSOC);
        
        if($has_justification_columns) {
            // Si les colonnes de justification existent
            $query_justifications = "SELECT 
                                    a.date_absence,
                                    p.nom as periode_nom,
                                    a.type_justificatif,
                                    a.chemin_justificatif,
                                    a.date_justification,
                                    a.commentaire_justification,
                                    COUNT(*) as nb_absences_justifiees
                                 FROM absences a
                                 LEFT JOIN periodes p ON a.periode_id = p.id
                                 WHERE a.etudiant_id = ? 
                                 AND a.est_justifie = 1
                                 GROUP BY a.date_absence, a.type_justificatif, a.chemin_justificatif, a.date_justification
                                 ORDER BY a.date_absence DESC";
        } else {
            // Si les colonnes de justification n'existent pas, utiliser une requête simplifiée
            $query_justifications = "SELECT 
                                    a.date_absence,
                                    p.nom as periode_nom,
                                    COUNT(*) as nb_absences_justifiees,
                                    MAX(a.date_justification) as date_justification
                                 FROM absences a
                                 LEFT JOIN periodes p ON a.periode_id = p.id
                                 WHERE a.etudiant_id = ? 
                                 AND a.est_justifie = 1
                                 GROUP BY a.date_absence, p.nom
                                 ORDER BY a.date_absence DESC";
        }
        
        $stmt_justifications = $db->prepare($query_justifications);
        $stmt_justifications->execute([$etudiant_id]);
        $justifications = $stmt_justifications->fetchAll(PDO::FETCH_ASSOC);
        
    } catch(Exception $e) {
        // En cas d'erreur, utiliser une requête de base
        $query_justifications = "SELECT 
                                a.date_absence,
                                p.nom as periode_nom,
                                COUNT(*) as nb_absences_justifiees
                             FROM absences a
                             LEFT JOIN periodes p ON a.periode_id = p.id
                             WHERE a.etudiant_id = ? 
                             AND a.est_justifie = 1
                             GROUP BY a.date_absence, p.nom
                             ORDER BY a.date_absence DESC";
        
        $stmt_justifications = $db->prepare($query_justifications);
        $stmt_justifications->execute([$etudiant_id]);
        $justifications = $stmt_justifications->fetchAll(PDO::FETCH_ASSOC);
    }
}

// Fonction pour formater le type de justificatif
function formaterTypeJustificatif($type) {
    if(empty($type)) return 'Non spécifié';
    
    $types = [
        'medical' => 'Certificat médical',
        'familial' => 'Motif familial',
        'administratif' => 'Démarche administrative',
        'autre' => 'Autre motif'
    ];
    return $types[$type] ?? $type;
}

// Fonction pour obtenir l'icône du fichier
function getFileIcon($filename) {
    if(empty($filename)) return 'fa-file';
    
    $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    $icons = [
        'pdf' => 'fa-file-pdf',
        'jpg' => 'fa-file-image',
        'jpeg' => 'fa-file-image',
        'png' => 'fa-file-image',
        'doc' => 'fa-file-word',
        'docx' => 'fa-file-word'
    ];
    return $icons[$extension] ?? 'fa-file';
}

// Fonction pour vérifier si un fichier existe
function fichierExiste($filename) {
    if(empty($filename)) return false;
    return file_exists('uploads/justificatifs/' . $filename);
}

// Fonction pour déterminer si un fichier peut être visualisé directement
function peutVisualiserDirectement($filename) {
    if(empty($filename)) return false;
    
    $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    $extensions_visualisables = ['pdf', 'jpg', 'jpeg', 'png', 'gif', 'bmp'];
    
    return in_array($extension, $extensions_visualisables);
}
?>

<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Consulter les Justifications</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        .student-info-card {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border-radius: 12px;
        }
        
        .justification-card {
            border-left: 4px solid #28a745;
            transition: all 0.3s ease;
        }
        
        .justification-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 15px rgba(0,0,0,0.1);
        }
        
        .file-card {
            background: #f8f9fa;
            border-radius: 8px;
            padding: 15px;
            border: 1px solid #dee2e6;
        }
        
        .btn-view-file {
            background: linear-gradient(135deg, #17a2b8, #138496);
            border: none;
            color: white;
            border-radius: 6px;
            padding: 8px 15px;
            transition: all 0.3s ease;
            margin: 2px;
        }
        
        .btn-view-file:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(23, 162, 184, 0.3);
        }
        
        .btn-preview-file {
            background: linear-gradient(135deg, #28a745, #20c997);
            border: none;
            color: white;
            border-radius: 6px;
            padding: 8px 15px;
            transition: all 0.3s ease;
            margin: 2px;
        }
        
        .btn-preview-file:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(40, 167, 69, 0.3);
        }
        
        .badge-type {
            font-size: 0.8em;
            padding: 6px 12px;
        }
        
        .search-section {
            background: #f8f9fa;
            border-radius: 10px;
            padding: 20px;
        }
        
        .nav-tabs .nav-link {
            border: none;
            color: #495057;
            font-weight: 500;
            padding: 12px 25px;
        }
        
        .nav-tabs .nav-link.active {
            background: #0d6efd;
            color: white;
            border-radius: 8px;
        }
        
        .empty-state {
            text-align: center;
            padding: 40px 20px;
            color: #6c757d;
        }
        
        .empty-state i {
            font-size: 4rem;
            margin-bottom: 20px;
            opacity: 0.5;
        }
        
        .file-actions {
            display: flex;
            flex-direction: column;
            gap: 5px;
        }
        
        .modal-preview .modal-dialog {
            max-width: 90%;
            max-height: 90vh;
        }
        
        .modal-preview .modal-body {
            padding: 0;
            text-align: center;
            background: #f8f9fa;
        }
        
        .modal-preview img,
        .modal-preview iframe {
            max-width: 100%;
            max-height: 80vh;
            border: none;
        }
        
        .file-info {
            background: white;
            padding: 10px;
            border-bottom: 1px solid #dee2e6;
        }
        
        /* Supprimer le style de la carte statistique */
        .stats-card {
            display: none;
        }
    </style>
</head>
<body>
    <div class="container mt-4">
        <div class="row">
            <div class="col-12">
                <div class="text-center mb-4">
                    <h2 class="display-5 fw-bold text-primary">
                        <i class="fas fa-file-alt me-2"></i>Consulter les Justifications
                    </h2>
                    <p class="text-muted">Consultation des justifications d'absences par étudiant</p>
                </div>
                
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
                            <a href="consulter_justifications.php" class="btn btn-success nav-btn active">
                                <i class="fas fa-file-alt me-2"></i>Consulter Justifications
                            </a>
                            <a href="absences_recurrentes.php" class="btn btn-warning nav-btn active">
                                <i class="fas fa-redo me-2"></i>Absences Récurrentes</a>
                            <a href="statistiques.php" class="btn btn-outline-success nav-btn">Statistiques</a>
                        </div>
                    </div>
                </div>

                <!-- Section de recherche -->
                <div class="card mb-4">
                    <div class="card-header bg-success text-white">
                        <h5 class="mb-0"><i class="fas fa-search me-2"></i>Rechercher un étudiant</h5>
                    </div>
                    <div class="card-body">
                        <!-- Navigation par onglets -->
                        <ul class="nav nav-tabs mb-4" id="searchTabs" role="tablist">
                            <li class="nav-item" role="presentation">
                                <button class="nav-link active" id="nom-tab" data-bs-toggle="tab" data-bs-target="#nom" type="button" role="tab">
                                    <i class="fas fa-user me-2"></i>Par nom d'étudiant
                                </button>
                            </li>
                            <li class="nav-item" role="presentation">
                                <button class="nav-link" id="classe-tab" data-bs-toggle="tab" data-bs-target="#classe" type="button" role="tab">
                                    <i class="fas fa-users me-2"></i>Par classe
                                </button>
                            </li>
                        </ul>
                        
                        <div class="tab-content" id="searchTabsContent">
                            <!-- Onglet Recherche par nom -->
                            <div class="tab-pane fade show active" id="nom" role="tabpanel">
                                <form method="post" class="row g-3 align-items-end">
                                    <div class="col-md-8">
                                        <label class="form-label fw-bold">Nom de l'étudiant</label>
                                        <input type="text" class="form-control" name="nom_etudiant" 
                                               placeholder="Entrez le nom ou prénom de l'étudiant" 
                                               value="<?php echo $_POST['nom_etudiant'] ?? ''; ?>" required>
                                        <div class="form-text">
                                            Vous pouvez rechercher par nom ou prénom
                                        </div>
                                    </div>
                                    <div class="col-md-4">
                                        <button type="submit" name="rechercher_etudiant" class="btn btn-primary w-100">
                                            <i class="fas fa-search me-2"></i> Rechercher
                                        </button>
                                    </div>
                                </form>
                            </div>
                            
                            <!-- Onglet Recherche par classe -->
                            <div class="tab-pane fade" id="classe" role="tabpanel">
                                <form method="post" class="row g-3 align-items-end">
                                    <div class="col-md-4">
                                        <label class="form-label fw-bold">Spécialité</label>
                                        <select class="form-select" name="specialite_id" id="specialiteSelect" required>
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
                                        <select class="form-select" name="annee_id" id="anneeSelect" required>
                                            <option value="">Choisir une année</option>
                                        </select>
                                    </div>
                                    
                                    <div class="col-md-4">
                                        <button type="submit" name="rechercher_etudiant" class="btn btn-primary w-100">
                                            <i class="fas fa-list me-2"></i> Lister les étudiants
                                        </button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Résultats de recherche par nom -->
                <?php if(isset($etudiants_liste) && !empty($etudiants_liste) && isset($_POST['nom_etudiant'])): ?>
                <div class="card mb-4">
                    <div class="card-header bg-info text-white">
                        <h5 class="mb-0">
                            <i class="fas fa-users me-2"></i>
                            Résultats de recherche pour "<?php echo htmlspecialchars($_POST['nom_etudiant']); ?>"
                            <span class="badge bg-light text-dark float-end"><?php echo count($etudiants_liste); ?> étudiant(s) trouvé(s)</span>
                        </h5>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-hover">
                                <thead class="table-light">
                                    <tr>
                                        <th>Matricule</th>
                                        <th>Nom et Prénom</th>
                                        <th>Spécialité</th>
                                        <th>Année</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach($etudiants_liste as $etudiant): ?>
                                    <tr>
                                        <td><code><?php echo $etudiant['matricule']; ?></code></td>
                                        <td>
                                            <strong><?php echo $etudiant['nom'] . ' ' . $etudiant['prenom']; ?></strong>
                                        </td>
                                        <td><?php echo $etudiant['specialite_nom']; ?></td>
                                        <td><?php echo $etudiant['annee_nom']; ?></td>
                                        <td>
                                            <a href="consulter_justifications.php?etudiant_id=<?php echo $etudiant['id']; ?>" 
                                               class="btn btn-outline-primary btn-sm">
                                                <i class="fas fa-eye me-1"></i> Voir justifications
                                            </a>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
                
                <!-- Résultats de recherche par classe -->
                <?php elseif(isset($etudiants_liste) && !empty($etudiants_liste) && isset($_POST['specialite_id'])): ?>
                <div class="card mb-4">
                    <div class="card-header bg-info text-white">
                        <h5 class="mb-0">
                            <i class="fas fa-users me-2"></i>
                            Liste des étudiants - <?php echo $specialite_nom . ' - ' . $annee_nom; ?>
                            <span class="badge bg-light text-dark float-end"><?php echo count($etudiants_liste); ?> étudiant(s)</span>
                        </h5>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-hover">
                                <thead class="table-light">
                                    <tr>
                                        <th>Matricule</th>
                                        <th>Nom et Prénom</th>
                                        <th>Spécialité</th>
                                        <th>Année</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach($etudiants_liste as $etudiant): ?>
                                    <tr>
                                        <td><code><?php echo $etudiant['matricule']; ?></code></td>
                                        <td>
                                            <strong><?php echo $etudiant['nom'] . ' ' . $etudiant['prenom']; ?></strong>
                                        </td>
                                        <td><?php echo $etudiant['specialite_nom']; ?></td>
                                        <td><?php echo $etudiant['annee_nom']; ?></td>
                                        <td>
                                            <a href="consulter_justifications.php?etudiant_id=<?php echo $etudiant['id']; ?>" 
                                               class="btn btn-outline-primary btn-sm">
                                                <i class="fas fa-eye me-1"></i> Voir justifications
                                            </a>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
                
                <?php elseif(isset($etudiants_liste) && empty($etudiants_liste) && isset($_POST['nom_etudiant'])): ?>
                <div class="alert alert-warning">
                    <i class="fas fa-exclamation-triangle me-2"></i>
                    Aucun étudiant trouvé pour le nom "<?php echo htmlspecialchars($_POST['nom_etudiant']); ?>".
                </div>
                <?php elseif(isset($etudiants_liste) && empty($etudiants_liste) && isset($_POST['specialite_id'])): ?>
                <div class="alert alert-warning">
                    <i class="fas fa-exclamation-triangle me-2"></i>
                    Aucun étudiant trouvé pour cette spécialité et année.
                </div>
                <?php endif; ?>

                <!-- Détails de l'étudiant et justifications -->
                <?php if($etudiant_details): ?>
                <div class="row">
                    <div class="col-md-4">
                        <!-- Carte informations étudiant -->
                        <div class="card student-info-card mb-4">
                            <div class="card-body">
                                <div class="text-center mb-3">
                                    <i class="fas fa-user-graduate fa-3x mb-3"></i>
                                    <h4 class="fw-bold"><?php echo $etudiant_details['nom'] . ' ' . $etudiant_details['prenom']; ?></h4>
                                </div>
                                <div class="student-info">
                                    <p><i class="fas fa-id-card me-2"></i> <strong>Matricule:</strong> <?php echo $etudiant_details['matricule']; ?></p>
                                    <p><i class="fas fa-graduation-cap me-2"></i> <strong>Spécialité:</strong> <?php echo $etudiant_details['specialite_nom']; ?></p>
                                    <p><i class="fas fa-calendar-alt me-2"></i> <strong>Année:</strong> <?php echo $etudiant_details['annee_nom']; ?></p>
                                </div>
                            </div>
                        </div>

                        <!-- Suppression de la carte statistique -->
                    </div>

                    <div class="col-md-8">
                        <!-- Liste des justifications -->
                        <div class="card">
                            <div class="card-header bg-success text-white">
                                <h5 class="mb-0">
                                    <i class="fas fa-file-alt me-2"></i>Justifications d'absences
                                    <span class="badge bg-light text-dark float-end"><?php echo count($justifications); ?> justification(s)</span>
                                </h5>
                            </div>
                            <div class="card-body">
                                <?php if(!empty($justifications)): ?>
                                    <?php foreach($justifications as $justification): ?>
                                    <div class="card justification-card mb-3">
                                        <div class="card-body">
                                            <div class="row">
                                                <div class="col-md-8">
                                                    <h6 class="fw-bold text-primary">
                                                        <i class="fas fa-calendar-day me-2"></i>
                                                        <?php echo date('d/m/Y', strtotime($justification['date_absence'])); ?>
                                                    </h6>
                                                    <div class="mb-2">
                                                        <span class="badge bg-info me-2">
                                                            <?php echo $justification['nb_absences_justifiees']; ?> absence(s) justifiée(s)
                                                        </span>
                                                        <?php if($justification['periode_nom']): ?>
                                                        <span class="badge bg-secondary">
                                                            <?php echo $justification['periode_nom']; ?>
                                                        </span>
                                                        <?php endif; ?>
                                                    </div>
                                                    
                                                    <?php if(isset($justification['type_justificatif'])): ?>
                                                    <div class="mb-2">
                                                        <span class="badge badge-type bg-warning text-dark">
                                                            <i class="fas fa-tag me-1"></i>
                                                            <?php echo formaterTypeJustificatif($justification['type_justificatif']); ?>
                                                        </span>
                                                    </div>
                                                    <?php endif; ?>
                                                    
                                                    <?php if(isset($justification['commentaire_justification']) && $justification['commentaire_justification']): ?>
                                                        <p class="mb-1"><strong>Commentaire:</strong> <?php echo $justification['commentaire_justification']; ?></p>
                                                    <?php endif; ?>
                                                    
                                                    <small class="text-muted">
                                                        <i class="fas fa-clock me-1"></i>
                                                        <?php if(isset($justification['date_justification'])): ?>
                                                            Justifié le <?php echo date('d/m/Y à H:i', strtotime($justification['date_justification'])); ?>
                                                        <?php else: ?>
                                                            Date de justification non disponible
                                                        <?php endif; ?>
                                                    </small>
                                                </div>
                                                <div class="col-md-4 text-end">
                                                    <?php if(isset($justification['chemin_justificatif']) && $justification['chemin_justificatif'] && fichierExiste($justification['chemin_justificatif'])): ?>
                                                        <div class="file-card">
                                                            <i class="fas <?php echo getFileIcon($justification['chemin_justificatif']); ?> fa-2x text-primary mb-2"></i>
                                                            <p class="small mb-2">Justificatif joint</p>
                                                            <div class="file-actions">
                                                                <?php if(peutVisualiserDirectement($justification['chemin_justificatif'])): ?>
                                                                    <button class="btn btn-preview-file" 
                                                                            data-bs-toggle="modal" 
                                                                            data-bs-target="#modalPreview"
                                                                            data-filename="<?php echo $justification['chemin_justificatif']; ?>"
                                                                            data-filetype="<?php echo pathinfo($justification['chemin_justificatif'], PATHINFO_EXTENSION); ?>">
                                                                        <i class="fas fa-eye me-1"></i> Voir
                                                                    </button>
                                                                <?php endif; ?>
                                                                <a href="uploads/justificatifs/<?php echo $justification['chemin_justificatif']; ?>" 
                                                                   target="_blank" class="btn btn-view-file">
                                                                    <i class="fas fa-download me-1"></i> Télécharger
                                                                </a>
                                                            </div>
                                                        </div>
                                                    <?php else: ?>
                                                        <div class="text-center">
                                                            <i class="fas fa-check-circle fa-2x text-success mb-2"></i>
                                                            <p class="small text-muted">Absence justifiée</p>
                                                        </div>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <div class="empty-state">
                                        <i class="fas fa-file-slash"></i>
                                        <h5>Aucune justification trouvée</h5>
                                        <p class="text-muted">Cet étudiant n'a aucune absence justifiée.</p>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
                
                <?php elseif(isset($_POST['rechercher_etudiant']) && !$etudiant_details && !isset($etudiants_liste)): ?>
                <div class="alert alert-warning text-center">
                    <i class="fas fa-exclamation-triangle fa-2x mb-3"></i>
                    <h5>Aucun étudiant trouvé</h5>
                    <p class="mb-0">Veuillez vérifier les critères de recherche.</p>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Modal de prévisualisation -->
    <div class="modal fade modal-preview" id="modalPreview" tabindex="-1" aria-labelledby="modalPreviewLabel" aria-hidden="true">
        <div class="modal-dialog modal-xl">
            <div class="modal-content">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title" id="modalPreviewLabel">
                        <i class="fas fa-eye me-2"></i>Prévisualisation du justificatif
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-0">
                    <div class="file-info">
                        <span id="previewFileName" class="fw-bold"></span>
                        <span id="previewFileSize" class="text-muted ms-2"></span>
                    </div>
                    <div id="previewContent">
                        <!-- Le contenu sera chargé dynamiquement -->
                    </div>
                </div>
                <div class="modal-footer">
                    <a href="#" id="downloadLink" class="btn btn-success">
                        <i class="fas fa-download me-1"></i> Télécharger
                    </a>
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                        <i class="fas fa-times me-1"></i> Fermer
                    </button>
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
                
                // Sélectionner l'année précédente si elle existe
                const previousAnneeId = <?php echo isset($_POST['annee_id']) ? $_POST['annee_id'] : 'null'; ?>;
                if (previousAnneeId) {
                    setTimeout(() => {
                        document.getElementById('anneeSelect').value = previousAnneeId;
                    }, 100);
                }
            }
        });

        // Gestion de la prévisualisation
        const modalPreview = document.getElementById('modalPreview');
        modalPreview.addEventListener('show.bs.modal', function (event) {
            const button = event.relatedTarget;
            const filename = button.getAttribute('data-filename');
            const filetype = button.getAttribute('data-filetype');
            const filepath = 'uploads/justificatifs/' + filename;
            
            document.getElementById('previewFileName').textContent = filename;
            document.getElementById('downloadLink').href = filepath;
            
            const previewContent = document.getElementById('previewContent');
            
            // Afficher un indicateur de chargement
            previewContent.innerHTML = `
                <div class="d-flex justify-content-center align-items-center" style="height: 400px;">
                    <div class="spinner-border text-primary" role="status">
                        <span class="visually-hidden">Chargement...</span>
                    </div>
                    <span class="ms-3">Chargement du fichier...</span>
                </div>
            `;
            
            // Charger le contenu selon le type de fichier
            setTimeout(() => {
                if (filetype.toLowerCase() === 'pdf') {
                    previewContent.innerHTML = `
                        <iframe src="${filepath}" width="100%" height="600px" style="border: none;">
                            Votre navigateur ne supporte pas l'affichage des PDF.
                        </iframe>
                    `;
                } else if (['jpg', 'jpeg', 'png', 'gif', 'bmp'].includes(filetype.toLowerCase())) {
                    previewContent.innerHTML = `
                        <img src="${filepath}" alt="${filename}" class="img-fluid" style="max-height: 70vh; object-fit: contain;">
                    `;
                } else {
                    previewContent.innerHTML = `
                        <div class="d-flex justify-content-center align-items-center" style="height: 400px;">
                            <div class="text-center">
                                <i class="fas fa-file fa-4x text-muted mb-3"></i>
                                <p>Ce type de fichier ne peut pas être prévisualisé.</p>
                                <p>Veuillez le télécharger pour le consulter.</p>
                            </div>
                        </div>
                    `;
                }
            }, 500);
        });

        // Nettoyer le modal quand il se ferme
        modalPreview.addEventListener('hidden.bs.modal', function () {
            document.getElementById('previewContent').innerHTML = '';
        });
    </script>
</body>
</html>