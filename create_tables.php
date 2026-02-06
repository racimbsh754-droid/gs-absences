<?php
require_once "config/database.php";

$database = new Database();
$db = $database->getConnection();

try {
    // Créer la table etudiants si elle n'existe pas
    $sql = "CREATE TABLE IF NOT EXISTS etudiants (
        id INT PRIMARY KEY AUTO_INCREMENT,
        matricule VARCHAR(20) UNIQUE NOT NULL,
        nom VARCHAR(100) NOT NULL,
        prenom VARCHAR(100) NOT NULL,
        email VARCHAR(255),
        specialite_id INT NOT NULL,
        annee_etude_id INT NOT NULL,
        est_radie TINYINT(1) DEFAULT 0,
        date_creation DATETIME DEFAULT CURRENT_TIMESTAMP
    )";
    
    $db->exec($sql);
    echo "Table 'etudiants' créée ou existe déjà.<br>";
    
    // Vérifier si la table specialites existe
    $sql = "CREATE TABLE IF NOT EXISTS specialites (
        id INT PRIMARY KEY AUTO_INCREMENT,
        nom VARCHAR(100) NOT NULL,
        duree_etudes INT DEFAULT 3
    )";
    
    $db->exec($sql);
    echo "Table 'specialites' créée ou existe déjà.<br>";
    
    // Insérer des spécialités par défaut si vide
    $check_spec = "SELECT COUNT(*) as count FROM specialites";
    $stmt = $db->prepare($check_spec);
    $stmt->execute();
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if($result['count'] == 0) {
        $specialites = [
            ['Informatique', 3],
            ['Gestion', 2],
            ['Commerce', 2],
            ['Comptabilité', 2]
        ];
        
        foreach($specialites as $spec) {
            $sql = "INSERT INTO specialites (nom, duree_etudes) VALUES (?, ?)";
            $stmt = $db->prepare($sql);
            $stmt->execute([$spec[0], $spec[1]]);
        }
        echo "Spécialités par défaut insérées.<br>";
    }
    
    echo "✅ Base de données prête !";
    
} catch(Exception $e) {
    echo "Erreur: " . $e->getMessage();
}
?>