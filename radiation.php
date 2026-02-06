<?php
session_start();
require_once "config/database.php";

$database = new Database();
$db = $database->getConnection();

// Vérifier si la table radiation existe et la créer si nécessaire
function ensureRadiationTableExists($db) {
    try {
        $query = "SELECT 1 FROM radiation LIMIT 1";
        $stmt = $db->prepare($query);
        $stmt->execute();
        return true;
    } catch (Exception $e) {
        // Table n'existe pas, la créer
        try {
            $query_create_table = "
                CREATE TABLE radiation (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    etudiant_id INT NOT NULL,
                    date_radiation DATETIME NOT NULL,
                    motif TEXT,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (etudiant_id) REFERENCES etudiants(id)
                )
            ";
            $db->exec($query_create_table);
            return true;
        } catch (Exception $e2) {
            error_log("Erreur création table radiation: " . $e2->getMessage());
            return false;
        }
    }
}

// Récupérer tous les étudiants radiés
function getEtudiantsRadies($db) {
    // Vérifier d'abord si la table radiation existe
    if (!ensureRadiationTableExists($db)) {
        return [];
    }
    
    $query = "
        SELECT e.id, e.matricule, e.nom, e.prenom, e.specialite_id, e.annee_etude_id,
               r.date_radiation, r.motif
        FROM etudiants e
        LEFT JOIN radiation r ON e.id = r.etudiant_id
        WHERE e.est_radie = 1
        ORDER BY r.date_radiation DESC, e.id DESC
    ";
    
    $stmt = $db->prepare($query);
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Récupérer les étudiants éligibles à la radiation (3 mises en demeure)
function getEtudiantsEligiblesRadiation($db) {
    $query = "
        SELECT e.id, e.matricule, e.nom, e.prenom, e.specialite_id, e.annee_etude_id,
               COUNT(m.id) as nb_mises_en_demeure,
               MAX(m.date_envoi) as derniere_mise
        FROM etudiants e
        JOIN mises_en_demeure m ON e.id = m.etudiant_id
        WHERE e.est_radie = 0
        GROUP BY e.id
        HAVING COUNT(m.id) >= 3
        ORDER BY nb_mises_en_demeure DESC, derniere_mise DESC
    ";
    
    $stmt = $db->prepare($query);
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Traitement AJAX pour la radiation manuelle
if (isset($_POST['action']) && $_POST['action'] == 'radier_etudiant_ajax') {
    $etudiant_id = $_POST['etudiant_id'];
    $motif = $_POST['motif'] ?? "Radiation pour absences répétées";
    
    $success = false;
    $message = "";
    
    try {
        // S'assurer que la table radiation existe
        ensureRadiationTableExists($db);
        
        // Commencer une transaction
        $db->beginTransaction();
        
        // Marquer l'étudiant comme radié
        $query_radiation = "UPDATE etudiants SET est_radie = 1 WHERE id = ?";
        $stmt_radiation = $db->prepare($query_radiation);
        
        if ($stmt_radiation->execute([$etudiant_id])) {
            
            // Enregistrer dans la table radiation
            $query_insert_radiation = "INSERT INTO radiation (etudiant_id, date_radiation, motif) 
                                     VALUES (?, NOW(), ?)";
            $stmt_insert_radiation = $db->prepare($query_insert_radiation);
            $stmt_insert_radiation->execute([$etudiant_id, $motif]);
            
            // Valider la transaction
            $db->commit();
            
            $message = "Étudiant radié avec succès!";
            $success = true;
            
        } else {
            $db->rollBack();
            $message = "Erreur lors de la radiation de l'étudiant.";
        }
        
    } catch (Exception $e) {
        $db->rollBack();
        $message = "Erreur lors de la radiation: " . $e->getMessage();
        error_log("Erreur radiation: " . $e->getMessage());
    }
    
    // Retourner la réponse en JSON
    header('Content-Type: application/json');
    echo json_encode(['success' => $success, 'message' => $message]);
    exit();
}

// Récupérer les données
$etudiants_radies = getEtudiantsRadies($db);
$etudiants_eligibles = getEtudiantsEligiblesRadiation($db);

// Fonction pour récupérer les informations spécialité/année
function getInfoEtudiant($db, $specialite_id, $annee_etude_id) {
    $query = "SELECT s.nom as specialite, ae.nom as annee 
              FROM specialites s, annees_etude ae 
              WHERE s.id = ? AND ae.id = ?";
    $stmt = $db->prepare($query);
    $stmt->execute([$specialite_id, $annee_etude_id]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

// Récupérer les statistiques pour la navigation
$total_alertes_radiation = count($etudiants_radies);
$total_alertes_conseil = 0;

try {
    // Alertes conseil de discipline
    $query_conseil = "SELECT COUNT(DISTINCT e.id) as total FROM etudiants e 
                      JOIN absences a ON e.id = a.etudiant_id 
                      WHERE e.est_radie = 0
                      GROUP BY e.id 
                      HAVING COUNT(DISTINCT a.date_absence) >= 10";
    $stmt_conseil = $db->prepare($query_conseil);
    $stmt_conseil->execute();
    $total_alertes_conseil = $stmt_conseil->rowCount();
} catch(Exception $e) {
    // Ignorer les erreurs
}
?>

<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Radiation des Étudiants</title>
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
        
        .eligible-row {
            border-left: 4px solid #ffc107;
        }
        
        .btn-radier {
            background: linear-gradient(135deg, #dc3545, #c82333);
            border: none;
            border-radius: 8px;
            padding: 8px 25px;
            font-weight: 600;
            color: white;
            transition: all 0.3s ease;
        }
        
        .btn-radier:hover {
            background: linear-gradient(135deg, #c82333, #dc3545);
            transform: translateY(-2px);
        }
        
        .btn-details {
            background: linear-gradient(135deg, #3498db, #2980b9);
            border: none;
            border-radius: 8px;
            padding: 6px 15px;
            font-weight: 500;
            color: white;
            transition: all 0.3s ease;
        }
        
        .btn-details:hover {
            background: linear-gradient(135deg, #2980b9, #3498db);
            transform: translateY(-2px);
        }
        
        .badge-radie {
            background: linear-gradient(135deg, #dc3545, #c82333);
            font-size: 0.8em;
            padding: 6px 10px;
        }
        
        .badge-eligible {
            background: linear-gradient(135deg, #ffc107, #e0a800);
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

        .empty-state {
            display: none;
        }

        .empty-state.show {
            display: block;
        }

        .warning-badge {
            background: linear-gradient(135deg, #8b0000, #a52a2a);
            animation: pulse 2s infinite;
        }

        @keyframes pulse {
            0% { transform: scale(1); }
            50% { transform: scale(1.05); }
            100% { transform: scale(1); }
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
    </style>
</head>
<body>
    <div class="container mt-4">
        <div class="row">
            <div class="col-12">
                <div class="text-center mb-4">
                    <h2 class="display-5 fw-bold text-danger">
                        <i class="fas fa-user-slash me-2"></i>Radiation des Étudiants
                    </h2>
                    <p class="text-muted">Gestion des radiations pour absences répétées</p>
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
                            <a href="mise_en_demeure.php" class="btn btn-outline-warning nav-btn">Mise en Demeure</a>
                            <a href="radiation.php" class="btn btn-danger nav-btn active">Radiation</a>
                            <a href="conseil_discipline.php" class="btn btn-outline-dark nav-btn">Conseil de Discipline</a>
                            <a href="absences_justifier.php" class="btn btn-outline-info nav-btn">Absences à Justifier</a>
                            <a href="consulter_justifications.php" class="btn btn-success nav-btn active">
                                <i class="fas fa-file-alt me-2"></i>Consulter Justifications
                            </a>
                            <a href="absences_recurrentes.php" class="btn btn-warning nav-btn active">
                                <i class="fas fa-redo me-2"></i>Absences Récurrentes
                                
                            <a href="statistiques.php" class="btn btn-outline-success nav-btn">Statistiques</a>
                        </div>
                    </div>
                </div>

                <!-- Cartes de statistiques -->
                <div class="row mb-4">
                    <div class="col-md-4">
                        <div class="stat-card">
                            <div class="stat-number"><?php echo count($etudiants_radies); ?></div>
                            <div class="stat-label">Étudiants Radiés</div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="stat-card" style="background: linear-gradient(135deg, #ffc107, #e0a800);">
                            <div class="stat-number"><?php echo count($etudiants_eligibles); ?></div>
                            <div class="stat-label">Éligibles à la Radiation</div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="stat-card" style="background: linear-gradient(135deg, #28a745, #20c997);">
                            <div class="stat-number"><?php echo $total_alertes_conseil; ?></div>
                            <div class="stat-label">Alertes Conseil</div>
                        </div>
                    </div>
                </div>

                <!-- Information -->
                <div class="alert alert-warning">
                    <h6 class="fw-bold"><i class="fas fa-exclamation-triangle me-2"></i>Procédure de radiation</h6>
                    <p class="mb-0">
                        La radiation est automatiquement déclenchée après <strong>3 mises en demeure</strong> pour absences répétées.
                        Cette action est <strong>irréversible</strong> et l'étudiant sera retiré de toutes les listes.
                    </p>
                </div>

                <!-- Étudiants éligibles à la radiation -->
                <div class="card">
                    <div class="card-header bg-warning text-dark">
                        <h5 class="mb-0">
                            <i class="fas fa-list me-2"></i>
                            Étudiants éligibles à la radiation (3 mises en demeure)
                            <span class="badge bg-danger float-end fs-6" id="eligibleCount">
                                <?php echo count($etudiants_eligibles); ?> étudiant(s)
                            </span>
                        </h5>
                    </div>
                    <div class="card-body">
                        <div id="eligibleSection" <?php echo empty($etudiants_eligibles) ? 'style="display: none;"' : ''; ?>>
                            <div class="table-responsive">
                                <table class="table table-hover">
                                    <thead class="table-light">
                                        <tr>
                                            <th>#</th>
                                            <th>Étudiant</th>
                                            <th>Spécialité</th>
                                            <th>Mises en demeure</th>
                                            <th>Dernière mise</th>
                                            <th class="text-center">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody id="eligibleTable">
                                        <?php foreach($etudiants_eligibles as $index => $etudiant): 
                                            $info_etudiant = getInfoEtudiant($db, $etudiant['specialite_id'], $etudiant['annee_etude_id']);
                                        ?>
                                        <tr class="student-row eligible-row" id="eligible-<?php echo $etudiant['id']; ?>">
                                            <td class="fw-bold"><?php echo $index + 1; ?></td>
                                            <td>
                                                <strong><?php echo $etudiant['nom'] . ' ' . $etudiant['prenom']; ?></strong>
                                                <br><small class="text-muted"><?php echo $etudiant['matricule']; ?></small>
                                            </td>
                                            <td><?php echo $info_etudiant['specialite'] . ' - ' . $info_etudiant['annee']; ?></td>
                                            <td>
                                                <span class="badge badge-eligible">
                                                    <?php echo $etudiant['nb_mises_en_demeure']; ?> mise(s)
                                                </span>
                                            </td>
                                            <td>
                                                <small class="text-muted">
                                                    <?php echo date('d/m/Y', strtotime($etudiant['derniere_mise'])); ?>
                                                </small>
                                            </td>
                                            <td class="text-center">
                                                <button type="button" class="btn btn-radier" onclick="radierEtudiant(<?php echo $etudiant['id']; ?>, '<?php echo $etudiant['nom'] . ' ' . $etudiant['prenom']; ?>')">
                                                    <i class="fas fa-user-slash me-1"></i>
                                                    Radier
                                                </button>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <div id="emptyEligible" class="text-center py-4 <?php echo empty($etudiants_eligibles) ? 'show' : ''; ?>">
                            <i class="fas fa-check-circle fa-3x text-success mb-3"></i>
                            <h5 class="text-success">Aucun étudiant éligible à la radiation</h5>
                            <p class="text-muted">Aucun étudiant n'a atteint 3 mises en demeure.</p>
                        </div>
                    </div>
                </div>

                <!-- Étudiants déjà radiés -->
                <div class="card">
                    <div class="card-header bg-danger text-white">
                        <h5 class="mb-0">
                            <i class="fas fa-archive me-2"></i>
                            Historique des Radiations
                            <span class="badge bg-dark float-end fs-6">
                                <?php echo count($etudiants_radies); ?> étudiant(s)
                            </span>
                        </h5>
                    </div>
                    <div class="card-body">
                        <div id="radiesSection" <?php echo empty($etudiants_radies) ? 'style="display: none;"' : ''; ?>>
                            <div class="table-responsive">
                                <table class="table table-hover">
                                    <thead class="table-light">
                                        <tr>
                                            <th>#</th>
                                            <th>Étudiant</th>
                                            <th>Spécialité</th>
                                            <th>Date de radiation</th>
                                            <th>Motif</th>
                                            <th class="text-center">Statut</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach($etudiants_radies as $index => $etudiant): 
                                            $info_etudiant = getInfoEtudiant($db, $etudiant['specialite_id'], $etudiant['annee_etude_id']);
                                        ?>
                                        <tr class="student-row">
                                            <td class="fw-bold"><?php echo $index + 1; ?></td>
                                            <td>
                                                <strong><?php echo $etudiant['nom'] . ' ' . $etudiant['prenom']; ?></strong>
                                                <br><small class="text-muted"><?php echo $etudiant['matricule']; ?></small>
                                            </td>
                                            <td><?php echo $info_etudiant['specialite'] . ' - ' . $info_etudiant['annee']; ?></td>
                                            <td>
                                                <small class="text-muted">
                                                    <?php echo $etudiant['date_radiation'] ? date('d/m/Y H:i', strtotime($etudiant['date_radiation'])) : 'N/A'; ?>
                                                </small>
                                            </td>
                                            <td>
                                                <small><?php echo $etudiant['motif'] ?? 'Absences répétées'; ?></small>
                                            </td>
                                            <td class="text-center">
                                                <span class="badge badge-radie">
                                                    <i class="fas fa-user-slash me-1"></i>
                                                    Radié
                                                </span>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <div id="emptyRadies" class="text-center py-4 <?php echo empty($etudiants_radies) ? 'show' : ''; ?>">
                            <i class="fas fa-info-circle fa-3x text-info mb-3"></i>
                            <h5 class="text-info">Aucun étudiant radié</h5>
                            <p class="text-muted">Aucun étudiant n'a été radié pour le moment.</p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        function radierEtudiant(etudiantId, nomEtudiant) {
            let message = `Êtes-vous sûr de vouloir radier l'étudiant ${nomEtudiant} ?\n\nCette action est irréversible et l'étudiant disparaîtra de toutes les listes.`;
            
            if (!confirm(message)) {
                return;
            }
            
            // Désactiver le bouton
            const button = event.target;
            button.disabled = true;
            button.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i> Radiation...';
            
            // Envoyer la requête AJAX
            const formData = new FormData();
            formData.append('action', 'radier_etudiant_ajax');
            formData.append('etudiant_id', etudiantId);
            formData.append('motif', 'Radiation pour 3 mises en demeure - Absences répétées');
            
            fetch('radiation.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    // Afficher le message de succès
                    showMessage(data.message, 'success');
                    
                    // Faire disparaître la ligne avec animation
                    const row = document.getElementById('eligible-' + etudiantId);
                    row.classList.add('fade-out');
                    
                    setTimeout(() => {
                        row.remove();
                        
                        // Mettre à jour le compteur d'étudiants éligibles
                        const eligibleCount = document.getElementById('eligibleCount');
                        const currentCount = parseInt(eligibleCount.textContent);
                        const newCount = currentCount - 1;
                        eligibleCount.textContent = newCount + ' étudiant(s)';
                        
                        // Si plus d'étudiants éligibles, afficher la section vide
                        if (newCount === 0) {
                            document.getElementById('eligibleSection').style.display = 'none';
                            document.getElementById('emptyEligible').classList.add('show');
                        }
                        
                        // Recharger la page après 2 secondes pour mettre à jour l'historique
                        setTimeout(() => {
                            location.reload();
                        }, 2000);
                    }, 500);
                    
                } else {
                    showMessage(data.message, 'danger');
                    // Réactiver le bouton en cas d'erreur
                    button.disabled = false;
                    button.innerHTML = '<i class="fas fa-user-slash me-1"></i> Radier';
                }
            })
            .catch(error => {
                console.error('Erreur:', error);
                showMessage('Erreur lors de la radiation', 'danger');
                // Réactiver le bouton en cas d'erreur
                button.disabled = false;
                button.innerHTML = '<i class="fas fa-user-slash me-1"></i> Radier';
            });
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
            
            // Auto-supprimer après 5 secondes
            setTimeout(() => {
                if (alertDiv.parentNode) {
                    alertDiv.remove();
                }
            }, 5000);
        }

        // Au chargement de la page, afficher les sections appropriées
        document.addEventListener('DOMContentLoaded', function() {
            const eligibleCount = <?php echo count($etudiants_eligibles); ?>;
            const radiesCount = <?php echo count($etudiants_radies); ?>;
            
            // Section éligibles
            if (eligibleCount === 0) {
                document.getElementById('eligibleSection').style.display = 'none';
                document.getElementById('emptyEligible').classList.add('show');
            }
            
            // Section radiés
            if (radiesCount === 0) {
                document.getElementById('radiesSection').style.display = 'none';
                document.getElementById('emptyRadies').classList.add('show');
            }
        });
    </script>
</body>
</html>