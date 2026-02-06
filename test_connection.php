<?php
// Activez l'affichage des erreurs
error_reporting(E_ALL);
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);

echo "<h1>Test de connexion et structure</h1>";

try {
    require_once "config/database.php";
    $database = new Database();
    $db = $database->getConnection();
    
    echo "<p style='color: green;'>✅ Connexion à la base de données réussie</p>";
    
    // Test de la table etudiants
    $query = "SHOW TABLES LIKE 'etudiants'";
    $stmt = $db->prepare($query);
    $stmt->execute();
    
    if ($stmt->rowCount() > 0) {
        echo "<p style='color: green;'>✅ Table 'etudiants' existe</p>";
        
        // Afficher la structure
        $query = "DESCRIBE etudiants";
        $stmt = $db->prepare($query);
        $stmt->execute();
        $structure = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        echo "<h3>Structure de la table etudiants :</h3>";
        echo "<table border='1'>";
        echo "<tr><th>Field</th><th>Type</th><th>Null</th><th>Key</th><th>Default</th><th>Extra</th></tr>";
        foreach($structure as $col) {
            echo "<tr>";
            echo "<td>{$col['Field']}</td>";
            echo "<td>{$col['Type']}</td>";
            echo "<td>{$col['Null']}</td>";
            echo "<td>{$col['Key']}</td>";
            echo "<td>{$col['Default']}</td>";
            echo "<td>{$col['Extra']}</td>";
            echo "</tr>";
        }
        echo "</table>";
    } else {
        echo "<p style='color: red;'>❌ Table 'etudiants' n'existe pas</p>";
    }
    
    // Test de la table specialites
    $query = "SHOW TABLES LIKE 'specialites'";
    $stmt = $db->prepare($query);
    $stmt->execute();
    
    if ($stmt->rowCount() > 0) {
        echo "<p style='color: green;'>✅ Table 'specialites' existe</p>";
        
        // Afficher les spécialités
        $query = "SELECT * FROM specialites";
        $stmt = $db->prepare($query);
        $stmt->execute();
        $specialites = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        echo "<h3>Spécialités disponibles :</h3>";
        echo "<table border='1'>";
        echo "<tr><th>ID</th><th>Nom</th><th>Durée</th></tr>";
        foreach($specialites as $spec) {
            echo "<tr>";
            echo "<td>{$spec['id']}</td>";
            echo "<td>{$spec['nom']}</td>";
            echo "<td>{$spec['duree_etudes']}</td>";
            echo "</tr>";
        }
        echo "</table>";
    } else {
        echo "<p style='color: red;'>❌ Table 'specialites' n'existe pas</p>";
    }
    
} catch(Exception $e) {
    echo "<p style='color: red;'>❌ Erreur: " . $e->getMessage() . "</p>";
}
?>