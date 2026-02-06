<?php
session_start();
require_once "config/database.php";

$database = new Database();
$db = $database->getConnection();

echo "<h2>Debug Structure Table etudiants</h2>";

// Vérifier la structure de la table
try {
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
    
} catch(Exception $e) {
    echo "Erreur: " . $e->getMessage();
}

// Vérifier les spécialités disponibles
echo "<h3>Spécialités disponibles :</h3>";
try {
    $query = "SELECT * FROM specialites";
    $stmt = $db->prepare($query);
    $stmt->execute();
    $specialites = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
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
    
} catch(Exception $e) {
    echo "Erreur: " . $e->getMessage();
}

// Vérifier les étudiants existants
echo "<h3>Étudiants existants :</h3>";
try {
    $query = "SELECT * FROM etudiants LIMIT 10";
    $stmt = $db->prepare($query);
    $stmt->execute();
    $etudiants = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    if(count($etudiants) > 0) {
        echo "<table border='1'>";
        echo "<tr>";
        foreach($etudiants[0] as $key => $value) {
            echo "<th>$key</th>";
        }
        echo "</tr>";
        foreach($etudiants as $etudiant) {
            echo "<tr>";
            foreach($etudiant as $value) {
                echo "<td>$value</td>";
            }
            echo "</tr>";
        }
        echo "</table>";
    } else {
        echo "Aucun étudiant dans la base de données.";
    }
    
} catch(Exception $e) {
    echo "Erreur: " . $e->getMessage();
}
?>