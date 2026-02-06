<?php
session_start();
require_once "config/database.php";

$database = new Database();
$db = $database->getConnection();

// Récupérer les spécialités
$query_specialites = "SELECT * FROM specialites ORDER BY nom";
$stmt_specialites = $db->prepare($query_specialites);
$stmt_specialites->execute();

$etudiants_avec_absences = [];
$specialite_nom = '';
$annee_nom = '';

// Traitement de la sélection de spécialité/année
if(isset($_POST['afficher_etudiants'])) {
    $specialite_id = $_POST['specialite_id'];
    $annee_id = $_POST['annee_id'];
    
    // Récupérer les noms pour l'affichage
    $query_spec = "SELECT nom FROM specialites WHERE id = ?";
    $stmt_spec = $db->prepare($query_spec);
    $stmt_spec->execute([$specialite_id]);
    $specialite_nom = $stmt_spec->fetchColumn();
    
    $query_annee = "SELECT nom FROM annees_etude WHERE id = ?";
    $stmt_annee = $db->prepare($query_annee);
    $stmt_annee->execute([$annee_id]);
    $annee_nom = $stmt_annee->fetchColumn();
    
    // Récupérer les étudiants avec leurs absences non justifiées (regroupées par date)
    $query = "SELECT 
                e.id,
                e.matricule, 
                e.nom, 
                e.prenom,
                COUNT(DISTINCT a.date_absence) as nb_jours_absence,
                GROUP_CONCAT(DISTINCT a.date_absence ORDER BY a.date_absence DESC) as dates_absences,
                GROUP_CONCAT(DISTINCT a.id) as absence_ids
              FROM etudiants e
              JOIN absences a ON e.id = a.etudiant_id 
              WHERE e.specialite_id = ? 
              AND e.annee_etude_id = ?
              AND e.est_radie = 0
              AND a.est_justifie = 0
              GROUP BY e.id
              HAVING nb_jours_absence > 0
              ORDER BY e.nom, e.prenom";
    
    $stmt = $db->prepare($query);
    $stmt->execute([$specialite_id, $annee_id]);
    $etudiants_avec_absences = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Traitement de la justification avec fichier
if(isset($_POST['justifier_absence'])) {
    $etudiant_id = $_POST['etudiant_id'];
    $date_absence = $_POST['date_absence'];
    $type_justificatif = $_POST['type_justificatif'];
    $commentaire = $_POST['commentaire'] ?? '';
    
    // Gestion du fichier uploadé
    $nom_fichier = '';
    if(isset($_FILES['justificatif_file']) && $_FILES['justificatif_file']['error'] === UPLOAD_ERR_OK) {
        $file = $_FILES['justificatif_file'];
        $extension = pathinfo($file['name'], PATHINFO_EXTENSION);
        $nom_fichier = 'justificatif_' . $etudiant_id . '_' . $date_absence . '_' . time() . '.' . $extension;
        $upload_dir = 'uploads/justificatifs/';
        
        // Créer le dossier s'il n'existe pas
        if(!is_dir($upload_dir)) {
            mkdir($upload_dir, 0777, true);
        }
        
        $upload_path = $upload_dir . $nom_fichier;
        
        // Déplacer le fichier uploadé
        if(move_uploaded_file($file['tmp_name'], $upload_path)) {
            // Marquer toutes les absences de cette date comme justifiées
            $query = "UPDATE absences 
                      SET est_justifie = 1, 
                          date_justification = NOW(),
                          type_justificatif = ?,
                          chemin_justificatif = ?,
                          commentaire_justification = ?
                      WHERE etudiant_id = ? 
                      AND date_absence = ? 
                      AND est_justifie = 0";
            
            $stmt = $db->prepare($query);
            
            if($stmt->execute([$type_justificatif, $nom_fichier, $commentaire, $etudiant_id, $date_absence])) {
                $_SESSION['success_message'] = "Absence du " . date('d/m/Y', strtotime($date_absence)) . " justifiée avec succès!";
            } else {
                $_SESSION['error_message'] = "Erreur lors de la justification de l'absence.";
            }
        } else {
            $_SESSION['error_message'] = "Erreur lors de l'upload du fichier.";
        }
    } else {
        $_SESSION['error_message'] = "Veuillez sélectionner un fichier justificatif.";
    }
    
    header("Location: absences_justifier.php");
    exit();
}

// Récupérer les dates d'absence groupées d'un étudiant
function getDatesAbsenceEtudiant($db, $etudiant_id) {
    $query = "SELECT 
                DATE(a.date_absence) as date_absence,
                COUNT(a.id) as nb_absences_jour,
                GROUP_CONCAT(p.nom SEPARATOR ', ') as periodes
              FROM absences a
              LEFT JOIN periodes p ON a.periode_id = p.id
              WHERE a.etudiant_id = ? 
              AND a.est_justifie = 0
              GROUP BY DATE(a.date_absence)
              ORDER BY a.date_absence DESC";
    
    $stmt = $db->prepare($query);
    $stmt->execute([$etudiant_id]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
?>

<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Justification des Absences</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        .student-card {
            border-left: 4px solid #dc3545;
            transition: all 0.3s ease;
        }
        
        .student-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 15px rgba(0,0,0,0.1);
        }
        
        .absence-date-card {
            border: 1px solid #dee2e6;
            border-radius: 8px;
            padding: 15px;
            margin-bottom: 10px;
            transition: all 0.3s ease;
        }
        
        .absence-date-card:hover {
            border-color: #0d6efd;
            background-color: #f8f9fa;
        }
        
        .btn-justify {
            background: linear-gradient(135deg, #198754, #157347);
            border: none;
            border-radius: 6px;
            padding: 8px 20px;
            color: white;
            transition: all 0.3s ease;
        }
        
        .btn-justify:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(25, 135, 84, 0.3);
        }
        
        .file-input-wrapper {
            position: relative;
            overflow: hidden;
            display: inline-block;
        }
        
        .file-input-wrapper input[type=file] {
            position: absolute;
            left: 0;
            top: 0;
            opacity: 0;
            cursor: pointer;
            width: 100%;
            height: 100%;
        }
        
        .file-input-label {
            display: inline-block;
            padding: 8px 15px;
            background: #6c757d;
            color: white;
            border-radius: 5px;
            cursor: pointer;
            transition: background 0.3s ease;
        }
        
        .file-input-label:hover {
            background: #5a6268;
        }
        
        .file-name {
            margin-left: 10px;
            font-style: italic;
            color: #6c757d;
        }
        
        .modal-content {
            border-radius: 12px;
            border: none;
            box-shadow: 0 10px 30px rgba(0,0,0,0.2);
        }
        
        .badge-periodes {
            background: linear-gradient(135deg, #6f42c1, #e83e8c);
            font-size: 0.75em;
        }
    </style>
</head>
<body>
    <div class="container mt-4">
        <div class="row">
            <div class="col-12">
                <div class="text-center mb-4">
                    <h2 class="display-5 fw-bold text-primary">
                        <i class="fas fa-check-circle me-2"></i>Justification des Absences
                    </h2>
                    <p class="text-muted">Gestion des justifications d'absences étudiantes</p>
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
                            <a href="absences_justifier.php" class="btn btn-info nav-btn active">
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

                <!-- Messages de succès/erreur -->
                <?php if(isset($_SESSION['success_message'])): ?>
                    <div class="alert alert-success alert-dismissible fade show" role="alert">
                        <i class="fas fa-check-circle me-2"></i><?php echo $_SESSION['success_message']; ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                    <?php unset($_SESSION['success_message']); ?>
                <?php endif; ?>

                <?php if(isset($_SESSION['error_message'])): ?>
                    <div class="alert alert-danger alert-dismissible fade show" role="alert">
                        <i class="fas fa-exclamation-triangle me-2"></i><?php echo $_SESSION['error_message']; ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                    <?php unset($_SESSION['error_message']); ?>
                <?php endif; ?>

                <!-- Formulaire de sélection -->
                <div class="card mb-4">
                    <div class="card-header bg-info text-white">
                        <h5 class="mb-0"><i class="fas fa-filter me-2"></i>Sélectionnez la spécialité et l'année</h5>
                    </div>
                    <div class="card-body">
                        <form method="post" id="formSelection">
                            <div class="row g-3">
                                <div class="col-md-6">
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
                                
                                <div class="col-md-6">
                                    <label class="form-label fw-bold">Année d'étude</label>
                                    <select class="form-select" name="annee_id" required id="anneeSelect">
                                        <option value="">Choisir une année</option>
                                    </select>
                                </div>
                            </div>
                            
                            <div class="mt-4 text-center">
                                <button type="submit" name="afficher_etudiants" class="btn btn-primary btn-lg">
                                    <i class="fas fa-users me-2"></i> Afficher les étudiants
                                </button>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Liste des étudiants avec absences -->
                <?php if(!empty($etudiants_avec_absences)): ?>
                <div class="card">
                    <div class="card-header bg-warning text-dark">
                        <h5 class="mb-0">
                            <i class="fas fa-users me-2"></i>
                            Étudiants avec absences non justifiées - 
                            <?php echo $specialite_nom . ' - ' . $annee_nom; ?>
                            <span class="badge bg-danger float-end"><?php echo count($etudiants_avec_absences); ?> étudiant(s)</span>
                        </h5>
                    </div>
                    <div class="card-body">
                        <?php foreach($etudiants_avec_absences as $etudiant): ?>
                        <div class="card student-card mb-4">
                            <div class="card-body">
                                <div class="row align-items-center">
                                    <div class="col-md-8">
                                        <h6 class="fw-bold mb-1">
                                            <?php echo $etudiant['nom'] . ' ' . $etudiant['prenom']; ?>
                                            <small class="text-muted">(<?php echo $etudiant['matricule']; ?>)</small>
                                        </h6>
                                        <p class="mb-0">
                                            <span class="badge bg-danger">
                                                <i class="fas fa-calendar-times me-1"></i>
                                                <?php echo $etudiant['nb_jours_absence']; ?> jour(s) d'absence à justifier
                                            </span>
                                        </p>
                                    </div>
                                    <div class="col-md-4 text-end">
                                        <button class="btn btn-outline-primary" 
                                                type="button" 
                                                data-bs-toggle="collapse" 
                                                data-bs-target="#absences-<?php echo $etudiant['id']; ?>">
                                            <i class="fas fa-list me-1"></i> Voir les dates
                                        </button>
                                    </div>
                                </div>
                                
                                <!-- Section des dates d'absence -->
                                <div class="collapse mt-3" id="absences-<?php echo $etudiant['id']; ?>">
                                    <div class="border rounded p-3 bg-light">
                                        <h6 class="fw-bold text-dark mb-3">
                                            <i class="fas fa-calendar-day me-2"></i>
                                            Dates d'absence à justifier :
                                        </h6>
                                        
                                        <?php 
                                        $dates_absences = getDatesAbsenceEtudiant($db, $etudiant['id']);
                                        if(!empty($dates_absences)): 
                                        ?>
                                            <?php foreach($dates_absences as $date_abs): ?>
                                            <div class="absence-date-card">
                                                <div class="row align-items-center">
                                                    <div class="col-md-8">
                                                        <h6 class="fw-bold text-primary mb-1">
                                                            <i class="fas fa-calendar me-2"></i>
                                                            <?php echo date('d/m/Y', strtotime($date_abs['date_absence'])); ?>
                                                        </h6>
                                                        <div class="mb-2">
                                                            <span class="badge bg-secondary me-1">
                                                                <?php echo $date_abs['nb_absences_jour']; ?> absence(s)
                                                            </span>
                                                            <?php if(!empty($date_abs['periodes'])): ?>
                                                                <span class="badge badge-periodes">
                                                                    Périodes: <?php echo $date_abs['periodes']; ?>
                                                                </span>
                                                            <?php endif; ?>
                                                        </div>
                                                    </div>
                                                    <div class="col-md-4 text-end">
                                                        <button class="btn btn-justify" 
                                                                data-bs-toggle="modal" 
                                                                data-bs-target="#modalJustification"
                                                                data-etudiant-id="<?php echo $etudiant['id']; ?>"
                                                                data-etudiant-nom="<?php echo $etudiant['nom'] . ' ' . $etudiant['prenom']; ?>"
                                                                data-date-absence="<?php echo $date_abs['date_absence']; ?>">
                                                            <i class="fas fa-upload me-1"></i> Importer justification
                                                        </button>
                                                    </div>
                                                </div>
                                            </div>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <div class="alert alert-info">
                                                <i class="fas fa-info-circle me-2"></i>
                                                Toutes les absences de cet étudiant sont déjà justifiées.
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                
                <?php elseif(isset($_POST['afficher_etudiants']) && empty($etudiants_avec_absences)): ?>
                <div class="alert alert-success text-center">
                    <i class="fas fa-check-circle fa-2x mb-3"></i> 
                    <h5>Aucune absence non justifiée trouvée.</h5>
                    <p class="mb-0">Toutes les absences sont déjà justifiées pour cette sélection.</p>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Modal de justification -->
    <div class="modal fade" id="modalJustification" tabindex="-1" aria-labelledby="modalJustificationLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title" id="modalJustificationLabel">
                        <i class="fas fa-file-upload me-2"></i>Justifier l'absence
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form method="post" enctype="multipart/form-data" id="formJustification">
                    <div class="modal-body">
                        <input type="hidden" name="etudiant_id" id="modalEtudiantId">
                        <input type="hidden" name="date_absence" id="modalDateAbsence">
                        
                        <div class="mb-3">
                            <label class="fw-bold">Étudiant</label>
                            <p class="form-control-plaintext" id="modalEtudiantNom"></p>
                        </div>
                        
                        <div class="mb-3">
                            <label class="fw-bold">Date d'absence</label>
                            <p class="form-control-plaintext" id="modalDateAbsenceDisplay"></p>
                        </div>
                        
                        <div class="mb-3">
                            <label for="type_justificatif" class="form-label fw-bold">Type de justificatif</label>
                            <select class="form-select" name="type_justificatif" id="type_justificatif" required>
                                <option value="">Choisir le type</option>
                                <option value="medical">Certificat médical</option>
                                <option value="familial">Motif familial</option>
                                <option value="administratif">Démarche administrative</option>
                                <option value="autre">Autre motif</option>
                            </select>
                        </div>
                        
                        <div class="mb-3">
                            <label for="justificatif_file" class="form-label fw-bold">Fichier justificatif</label>
                            <div class="file-input-wrapper">
                                <button type="button" class="file-input-label">
                                    <i class="fas fa-paperclip me-2"></i>Choisir un fichier
                                </button>
                                <input type="file" name="justificatif_file" id="justificatif_file" 
                                       accept=".pdf,.jpg,.jpeg,.png,.doc,.docx" required>
                            </div>
                            <span class="file-name" id="fileName">Aucun fichier sélectionné</span>
                            <div class="form-text">
                                Formats acceptés : PDF, JPG, JPEG, PNG, DOC, DOCX (Max: 5MB)
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <label for="commentaire" class="form-label fw-bold">Commentaire (optionnel)</label>
                            <textarea class="form-control" name="commentaire" id="commentaire" 
                                      rows="3" placeholder="Ajoutez un commentaire si nécessaire..."></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                            <i class="fas fa-times me-1"></i> Annuler
                        </button>
                        <button type="submit" name="justifier_absence" class="btn btn-success">
                            <i class="fas fa-check me-1"></i> Valider la justification
                        </button>
                    </div>
                </form>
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

        // Gestion du modal de justification
        const modalJustification = document.getElementById('modalJustification');
        modalJustification.addEventListener('show.bs.modal', function (event) {
            const button = event.relatedTarget;
            const etudiantId = button.getAttribute('data-etudiant-id');
            const etudiantNom = button.getAttribute('data-etudiant-nom');
            const dateAbsence = button.getAttribute('data-date-absence');
            
            document.getElementById('modalEtudiantId').value = etudiantId;
            document.getElementById('modalEtudiantNom').textContent = etudiantNom;
            document.getElementById('modalDateAbsence').value = dateAbsence;
            document.getElementById('modalDateAbsenceDisplay').textContent = 
                new Date(dateAbsence).toLocaleDateString('fr-FR');
            
            // Réinitialiser le formulaire
            document.getElementById('formJustification').reset();
            document.getElementById('fileName').textContent = 'Aucun fichier sélectionné';
        });

        // Afficher le nom du fichier sélectionné
        document.getElementById('justificatif_file').addEventListener('change', function(e) {
            const fileName = e.target.files[0] ? e.target.files[0].name : 'Aucun fichier sélectionné';
            document.getElementById('fileName').textContent = fileName;
        });

        // Validation du formulaire de justification
        document.getElementById('formJustification').addEventListener('submit', function(e) {
            const fileInput = document.getElementById('justificatif_file');
            const typeSelect = document.getElementById('type_justificatif');
            
            if (!fileInput.files[0]) {
                e.preventDefault();
                alert('Veuillez sélectionner un fichier justificatif.');
                return;
            }
            
            if (!typeSelect.value) {
                e.preventDefault();
                alert('Veuillez sélectionner le type de justificatif.');
                return;
            }
            
            // Vérifier la taille du fichier (5MB max)
            const fileSize = fileInput.files[0].size;
            const maxSize = 5 * 1024 * 1024; // 5MB
            if (fileSize > maxSize) {
                e.preventDefault();
                alert('Le fichier est trop volumineux. Taille maximum: 5MB.');
                return;
            }
        });
    </script>
</body>
</html>