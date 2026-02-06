<?php
// Activez l'affichage des erreurs
error_reporting(E_ALL);
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);

session_start();

echo "<!DOCTYPE html>
<html>
<head>
    <title>Debug Ajout Étudiant</title>
    <style>
        body { font-family: Arial, sans-serif; margin: 20px; }
        .success { color: green; font-weight: bold; }
        .error { color: red; font-weight: bold; }
        .info { color: blue; }
        pre { background: #f4f4f4; padding: 10px; border-left: 3px solid #ccc; }
    </style>
</head>
<body>
    <h1>Debug - Ajout d'étudiant</h1>";

echo "<div class='info'>Méthode HTTP: " . $_SERVER['REQUEST_METHOD'] . "</div>";

if($_SERVER['REQUEST_METHOD'] == 'POST') {
    echo "<pre>Données POST reçues:\n" . print_r($_POST, true) . "</pre>";
    
    try {
        require_once "config/database.php";
        $database = new Database();
        $db = $database->getConnection();
        
        echo "<div class='success'>✅ Connexion à la base de données réussie</div>";
        
        // Vérifier les données
        $nom = $_POST['nom'] ?? '';
        $prenom = $_POST['prenom'] ?? '';
        $specialite_id = $_POST['specialite_id'] ?? '';
        $annee_etude_id = $_POST['annee_etude_id'] ?? '';
        $email = $_POST['email'] ?? null;
        
        echo "<div class='info'>Données extraites:</div>";
        echo "<pre>";
        echo "Nom: $nom\n";
        echo "Prénom: $prenom\n";
        echo "Spécialité ID: $specialite_id\n";
        echo "Année étude ID: $annee_etude_id\n";
        echo "Email: $email\n";
        echo "</pre>";
        
        // Validation
        if(empty($nom) || empty($prenom) || empty($specialite_id) || empty($annee_etude_id)) {
            throw new Exception("Tous les champs obligatoires doivent être remplis");
        }
        
        // Validation de l'email (optionnel)
        if (!empty($email) && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new Exception("Format d'email invalide");
        }
        
        // Vérifier que la spécialité existe
        $query_check = "SELECT id, nom FROM specialites WHERE id = ?";
        $stmt_check = $db->prepare($query_check);
        $stmt_check->execute([$specialite_id]);
        $specialite = $stmt_check->fetch(PDO::FETCH_ASSOC);
        
        if (!$specialite) {
            throw new Exception("La spécialité ID $specialite_id n'existe pas");
        }
        
        echo "<div class='success'>✅ Spécialité trouvée: " . $specialite['nom'] . "</div>";
        
        // Générer matricule
        $annee_courante = date('Y');
        $query_count = "SELECT COUNT(*) as total FROM etudiants";
        $stmt_count = $db->prepare($query_count);
        $stmt_count->execute();
        $result = $stmt_count->fetch(PDO::FETCH_ASSOC);
        $numero_sequence = $result['total'] + 1;
        $matricule = 'ETU' . $annee_courante . str_pad($numero_sequence, 4, '0', STR_PAD_LEFT);
        
        echo "<div class='success'>✅ Matricule généré: $matricule</div>";
        
        // Insertion
        $query = "INSERT INTO etudiants (matricule, nom, prenom, email, specialite_id, annee_etude_id, est_radie) 
                  VALUES (?, ?, ?, ?, ?, ?, 0)";
        
        echo "<div class='info'>Requête SQL:</div>";
        echo "<pre>$query</pre>";
        
        $stmt = $db->prepare($query);
        $params = [$matricule, $nom, $prenom, $email, $specialite_id, $annee_etude_id];
        
        echo "<div class='info'>Paramètres:</div>";
        echo "<pre>" . print_r($params, true) . "</pre>";
        
        $result = $stmt->execute($params);
        
        if($result) {
            $last_id = $db->lastInsertId();
            echo "<div class='success'>🎉 ÉTUDIANT AJOUTÉ AVEC SUCCÈS!</div>";
            echo "<div class='success'>ID: $last_id, Matricule: $matricule</div>";
            
            $_SESSION['success_message'] = "Étudiant ajouté avec succès! Matricule: " . $matricule;
            
            // Redirection après succès
            echo "<script>
                setTimeout(function() {
                    window.location.href = 'gerer_absences.php';
                }, 2000);
            </script>";
        } else {
            throw new Exception("Erreur lors de l'exécution de la requête INSERT");
        }
        
    } catch(Exception $e) {
        echo "<div class='error'>❌ ERREUR: " . $e->getMessage() . "</div>";
        $_SESSION['error_message'] = "Erreur lors de l'ajout: " . $e->getMessage();
    }
} else {
    echo "<div class='error'>❌ Méthode non POST</div>";
}

echo "<hr>";
echo "<a href='gerer_absences.php'>Retour à la gestion des absences</a>";
echo "</body></html>";
?>