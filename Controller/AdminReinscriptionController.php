<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Annotation\Route;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

class AdminReinscriptionController extends AbstractController
{
    private $logger;

    public function __construct(LoggerInterface $logger)
    {
        $this->logger = $logger;
    }

    #[Route('/reinscriptions/list', name: 'reinscriptions_list', methods: ['GET'])]
    public function listReinscriptions(
        #[Autowired(property: 'etudiant')] EntityManagerInterface $etudiantEntityManager,
        #[Autowired(property: 'customer')] EntityManagerInterface $customerEntityManager
    ): Response {
        if (!$this->getUser() || !in_array('ROLE_ADMIN', $this->getUser()->getRoles())) {
            $this->addFlash('error', 'Accès réservé aux administrateurs.');
            return $this->redirectToRoute('app_dashboard');
        }

        $reinscriptions = [];
        $niveaux = [];
        try {
            $etudiantConnection = $etudiantEntityManager->getConnection();
            $reinscriptionsQuery = "
                SELECT rd.id, rd.doctorant_id, rd.doctorant_full_name, rd.discipline, rd.specialite, 
                       rd.intitule_these, rd.statut, rd.pdf_path, i.niveau_id, n.intitule as niveau_intitule
                FROM reinscription_details rd
                LEFT JOIN inscription i ON rd.doctorant_id = i.doctorant_id AND i.annee = (
                    SELECT MAX(annee) FROM inscription WHERE doctorant_id = rd.doctorant_id
                )
                LEFT JOIN niveau n ON i.niveau_id = n.id
            ";
            $reinscriptions = $etudiantConnection->executeQuery($reinscriptionsQuery)->fetchAllAssociative();

            $niveauxQuery = "SELECT id, intitule FROM niveau ORDER BY id";
            $niveaux = $etudiantConnection->executeQuery($niveauxQuery)->fetchAllAssociative();

            foreach ($reinscriptions as &$reinscription) {
                if (!empty($reinscription['pdf_path'])) {
                    $reinscription['pdf_url'] = '/uploads/Reinscription_fd/' . $reinscription['pdf_path'];
                } else {
                    $reinscription['pdf_url'] = null;
                }
            }
        } catch (\Exception $e) {
            $this->logger->error('Error fetching reinscriptions: ' . $e->getMessage());
            $this->addFlash('error', 'Une erreur est survenue lors de la récupération des réinscriptions: ' . $e->getMessage());
            $reinscriptions = [];
        }

        return $this->render('admin/reinscriptions_list.html.twig', [
            'reinscriptions' => $reinscriptions,
            'niveaux' => $niveaux
        ]);
    }

#[Route('/reinscription/validate/{id}', name: 'reinscription_validate', methods: ['POST'])]
    public function validateReinscription(
        int $id,
        Request $request,
        #[Autowired(property: 'etudiant')] EntityManagerInterface $etudiantEntityManager
    ): JsonResponse {
        $this->logger->info("Starting validation for reinscription ID: $id");
        $this->logger->info('Request data: ' . json_encode($request->request->all()));

        if (!$this->getUser() || !in_array('ROLE_ADMIN', $this->getUser()->getRoles())) {
            $this->logger->warning("Unauthorized access attempt for reinscription ID: $id");
            return new JsonResponse(['success' => false, 'message' => 'Accès réservé aux administrateurs.'], 403);
        }

        try {
            $etudiantConnection = $etudiantEntityManager->getConnection();

            $reinscriptionQuery = "
                SELECT doctorant_id, doctorant_full_name, statut, pdf_path 
                FROM reinscription_details 
                WHERE id = :id
            ";
            $reinscription = $etudiantConnection->executeQuery($reinscriptionQuery, ['id' => $id])->fetchAssociative();

            if (!$reinscription) {
                $this->logger->warning("Reinscription ID: $id not found");
                return new JsonResponse(['success' => false, 'message' => 'Demande de réinscription introuvable.'], 404);
            }

            if ($reinscription['statut'] === 'Validée') {
                $this->logger->warning("Reinscription ID: $id already validated");
                return new JsonResponse(['success' => false, 'message' => 'Cette demande est déjà validée.'], 400);
            }

            if ($reinscription['statut'] !== 'En cours') {
                $this->logger->warning("Reinscription ID: $id has invalid status: {$reinscription['statut']}");
                return new JsonResponse(['success' => false, 'message' => 'Cette demande ne peut pas être validée (statut: ' . $reinscription['statut'] . ').'], 400);
            }

            $niveauId = $request->request->get('niveau_id');
            $annee = $request->request->get('annee');
            $this->logger->info("Received niveau_id: $niveauId, annee: $annee for reinscription ID: $id");

            if (!$niveauId || !$annee) {
                $this->logger->warning("Missing niveau_id or annee for reinscription ID: $id");
                return new JsonResponse(['success' => false, 'message' => 'Niveau et année sont requis.'], 400);
            }

            $niveauQuery = "SELECT intitule FROM niveau WHERE id = :niveau_id";

            $niveau = $etudiantConnection->executeQuery($niveauQuery, ['niveau_id' => $niveauId])->fetchAssociative();

            if (!$niveau) {
                $this->logger->warning("Invalid niveau_id: $niveauId for reinscription ID: $id");
                return new JsonResponse(['success' => false, 'message' => 'Niveau invalide.'], 400);
            }

            // Validate annee format (single year: YYYY)
            if (!preg_match('/^\d{4}$/', $annee)) {
                $this->logger->warning("Invalid annee format for reinscription ID: $id, received: '$annee'");
                return new JsonResponse(['success' => false, 'message' => "Format de l'année invalide. Reçu: '$annee', attendu: format YYYY (ex: 2025)"], 400);
            }

            // Validate that the year is within a reasonable range
            $currentYear = (int)date('Y');
            $year = (int)$annee;
            if ($year < ($currentYear - 1) || $year > ($currentYear + 10)) {
                $this->logger->warning("Year out of range for reinscription ID: $id, received: '$annee'");
                return new JsonResponse(['success' => false, 'message' => "L'année doit être comprise entre " . ($currentYear - 1) . " et " . ($currentYear + 10) . ". Reçu: '$annee'"], 400);
            }

            $etudiantConnection->beginTransaction();
            try {
                $updateStatutQuery = "UPDATE reinscription_details SET statut = 'Validée' WHERE id = :id";
                $etudiantConnection->executeStatement($updateStatutQuery, ['id' => $id]);
                $this->logger->info("Updated reinscription_details statut to Validée for ID: $id");

                $insertInscriptionQuery = "
                    INSERT INTO inscription (doctorant_id, doctorant_fullname, niveau_id, niveau_intitule, annee, piece_jointe)
                    VALUES (:doctorant_id, :doctorant_fullname, :niveau_id, :niveau_intitule, :annee, :piece_jointe)
                ";
                $etudiantConnection->executeStatement($insertInscriptionQuery, [
                    'doctorant_id' => $reinscription['doctorant_id'],
                    'doctorant_fullname' => $reinscription['doctorant_full_name'],
                    'niveau_id' => $niveauId,
                    'niveau_intitule' => $niveau['intitule'],
                    'annee' => $annee,
                    'piece_jointe' => $reinscription['pdf_path'] ?? null
                ]);
                $pieceJointe = isset($reinscription['pdf_path']) ? $reinscription['pdf_path'] : 'NULL';
                $this->logger->info("Created new inscription record for doctorant_id: {$reinscription['doctorant_id']}, niveau_id: $niveauId, annee: $annee, piece_jointe: {$pieceJointe}");

                $etudiantConnection->commit();
                $this->logger->info("Validation successful for reinscription ID: $id");
                return new JsonResponse(['success' => true, 'message' => 'Demande de réinscription validée avec succès.']);
            } catch (\Exception $e) {
                $etudiantConnection->rollBack();
                $this->logger->error("Transaction failed for reinscription ID: $id, error: " . $e->getMessage());
                return new JsonResponse(['success' => false, 'message' => 'Erreur lors de la validation: ' . $e->getMessage()], 500);
            }
        } catch (\Exception $e) {
            $this->logger->error("Error during validation for reinscription ID: $id, error: " . $e->getMessage());
            return new JsonResponse(['success' => false, 'message' => 'Erreur lors de la validation: ' . $e->getMessage()], 500);
        }
    }

    #[Route('/reinscription/refuse/{id}', name: 'reinscription_refuse', methods: ['POST'])]
    public function refuseReinscription(
        int $id,
        Request $request,
        #[Autowired(property: 'etudiant')] EntityManagerInterface $etudiantEntityManager
    ): JsonResponse {
        $this->logger->info("Starting refusal for reinscription ID: $id");
        $this->logger->info('Request data: ' . json_encode($request->request->all()));

        if (!$this->getUser() || !in_array('ROLE_ADMIN', $this->getUser()->getRoles())) {
            $this->logger->warning("Unauthorized access attempt for reinscription ID: $id");
            return new JsonResponse(['success' => false, 'message' => 'Accès réservé aux administrateurs.'], 403);
        }

        try {
            $etudiantConnection = $etudiantEntityManager->getConnection();

            $reinscriptionQuery = "SELECT statut FROM reinscription_details WHERE id = :id";
            $reinscription = $etudiantConnection->executeQuery($reinscriptionQuery, ['id' => $id])->fetchAssociative();

            if (!$reinscription) {
                $this->logger->warning("Reinscription ID: $id not found");
                return new JsonResponse(['success' => false, 'message' => 'Demande de réinscription introuvable.'], 404);
            }

            if ($reinscription['statut'] !== 'En cours') {
                $this->logger->warning("Reinscription ID: $id has invalid status: {$reinscription['statut']}");
                return new JsonResponse(['success' => false, 'message' => 'Cette demande ne peut pas être refusée (statut: ' . $reinscription['statut'] . ').'], 400);
            }

            $motif = $request->request->get('motif');
            if (!$motif || trim($motif) === '') {
                $this->logger->warning("Missing motif for reinscription ID: $id");
                return new JsonResponse(['success' => false, 'message' => 'Le motif de refus est requis.'], 400);
            }

            $updateStatutQuery = "UPDATE reinscription_details SET statut = :statut WHERE id = :id";
            $etudiantConnection->executeStatement($updateStatutQuery, [
                'id' => $id,
                'statut' => 'Refusé: ' . $motif
            ]);
            $this->logger->info("Refused reinscription ID: $id with motif: $motif");

            return new JsonResponse(['success' => true, 'message' => 'Demande de réinscription refusée avec succès.']);
        } catch (\Exception $e) {
            $this->logger->error("Error during refusal for reinscription ID: $id, error: " . $e->getMessage());
            return new JsonResponse(['success' => false, 'message' => 'Erreur lors du refus: ' . $e->getMessage()], 500);
        }
    }
}