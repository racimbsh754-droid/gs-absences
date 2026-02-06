<?php
session_start();
require_once "config/database.php";

$database = new Database();
$db = $database->getConnection();

// Noms et prénoms algériens/common pour créer des étudiants réalistes
$noms = [
    'Benali', 'Kaci', 'Mansouri', 'Boucher', 'Laribi', 'Saidi', 'Taleb', 
    'Hakimi', 'Zitouni', 'Bouchene', 'Guetta', 'Salem', 'Khaldi', 'Mokhtari',
    'Bouziane', 'Hamidi', 'Rahmani', 'Boukharouba', 'Chaoui', 'Dahmani',
    'Ferhat', 'Gacem', 'Hadj', 'Kheddar', 'Meziani', 'Nacer', 'Ouali',
    'Sahraoui', 'Younes', 'Zerrouki'
];

$prenoms_masculins = [
    'Mohamed', 'Ahmed', 'Youssef', 'Karim', 'Bilal', 'Rachid', 'Samir',
    'Nassim', 'Farid', 'Khalil', 'Adel', 'Hakim', 'Mounir', 'Sofiane',
    'Yacine', 'Reda', 'Walid', 'Anis', 'Nadir', 'Omar', 'Ali', 'Hocine',
    'Mustapha', 'Abdelkader', 'Salim', 'Tarek', 'Zinedine', 'Ryad', 'Ilyes'
];

$prenoms_feminins = [
    'Fatima', 'Aicha', 'Nour', 'Samira', 'Leila', 'Yasmina', 'Sofia',
    'Khadidja', 'Zohra', 'Salima', 'Nadia', 'Rym', 'Djamila', 'Soraya',
    'Malika', 'Amel', 'Nawel', 'Sarah', 'Ines', 'Lynda', 'Chahinez',
    'Meriem', 'Houda', 'Rachida', 'Zahra', 'Halima', 'Souad', 'Donia'
];

function genererMatricule($specialite, $annee, $numero) {
    $prefixe = substr($specialite, 0, 2);
    $annee_courte = date('y');
    return strtoupper($prefixe) . $annee_courte . str_pad($annee, 2, '0', STR_PAD_LEFT) . str_pad($numero, 3, '0', STR_PAD_LEFT);
}

try {
    // Récupérer les spécialités
    $query_specialites = "SELECT * FROM specialites";
    $stmt_specialites = $db->prepare($query_specialites);
    $stmt_specialites->execute();
    $specialites = $stmt_specialites->fetchAll(PDO::FETCH_ASSOC);

    // Récupérer les années d'étude
    $query_annees = "SELECT * FROM annees_etude";
    $stmt_annees = $db->prepare($query_annees);
    $stmt_annees->execute();
    $annees = $stmt_annees->fetchAll(PDO::FETCH_ASSOC);

    echo "<h2>Génération des étudiants de test</h2>";
    
    $total_etudiants = 0;

    foreach($specialites as $specialite) {
        echo "<h3>Spécialité: {$specialite['nom']} ({$specialite['duree_etudes']} ans)</h3>";
        
        // Déterminer le nombre d'années pour cette spécialité
        $annees_specialite = array_filter($annees, function($annee) use ($specialite) {
            return $annee['niveau'] <= $specialite['duree_etudes'];
        });

        foreach($annees_specialite as $annee) {
            // Générer entre 15 et 25 étudiants par année
            $nb_etudiants = rand(15, 25);
            echo "→ Année {$annee['nom']}: {$nb_etudiants} étudiants<br>";
            
            for($i = 1; $i <= $nb_etudiants; $i++) {
                // Déterminer le genre (50/50)
                $genre = rand(0, 1) ? 'M' : 'F';
                
                // Choisir un nom et prénom selon le genre
                $nom = $noms[array_rand($noms)];
                $prenom = $genre == 'M' 
                    ? $prenoms_masculins[array_rand($prenoms_masculins)]
                    : $prenoms_feminins[array_rand($prenoms_feminins)];
                
                // Générer un matricule unique
                $matricule = genererMatricule($specialite['nom'], $annee['niveau'], $i);
                
                // Insérer l'étudiant
                $query = "INSERT IGNORE INTO etudiants (matricule, nom, prenom, specialite_id, annee_etude_id) 
                          VALUES (?, ?, ?, ?, ?)";
                $stmt = $db->prepare($query);
                
                try {
                    $stmt->execute([$matricule, $nom, $prenom, $specialite['id'], $annee['id']]);
                    $total_etudiants++;
                } catch(PDOException $e) {
                    // En cas de doublon de matricule, régénérer
                    if($e->getCode() == '23000') {
                        $matricule = genererMatricule($specialite['nom'], $annee['niveau'], $i + 100);
                        $stmt->execute([$matricule, $nom, $prenom, $specialite['id'], $annee['id']]);
                        $total_etudiants++;
                    }
                }
            }
        }
        echo "<br>";
    }

    echo "<div class='alert alert-success'><strong>Génération terminée !</strong> {$total_etudiants} étudiants créés.</div>";

    // Afficher un récapitulatif
    echo "<h3>Récapitulatif par spécialité:</h3>";
    $query_recap = "SELECT s.nom as specialite, a.nom as annee, COUNT(e.id) as nb_etudiants
                    FROM etudiants e
                    JOIN specialites s ON e.specialite_id = s.id
                    JOIN annees_etude a ON e.annee_etude_id = a.id
                    GROUP BY s.nom, a.nom
                    ORDER BY s.nom, a.niveau";
    $stmt_recap = $db->prepare($query_recap);
    $stmt_recap->execute();
    $recap = $stmt_recap->fetchAll(PDO::FETCH_ASSOC);

    echo "<table class='table table-bordered table-striped'>";
    echo "<thead><tr><th>Spécialité</th><th>Année</th><th>Nombre d'étudiants</th></tr></thead>";
    echo "<tbody>";
    foreach($recap as $ligne) {
        echo "<tr>
                <td>{$ligne['specialite']}</td>
                <td>{$ligne['annee']}</td>
                <td>{$ligne['nb_etudiants']}</td>
              </tr>";
    }
    echo "</tbody></table>";

} catch(PDOException $exception) {
    echo "<div class='alert alert-danger'>Erreur: " . $exception->getMessage() . "</div>";
}
?>

<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Génération des étudiants</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body>
    <div class="container mt-4">
        <?php if(isset($message)) echo $message; ?>
        
        <div class="mt-4">
            <a href="gerer_absences.php" class="btn btn-primary">Tester la gestion des absences</a>
            <a href="index.php" class="btn btn-secondary">Retour à l'accueil</a>
        </div>
    </div>
</body>
</html>