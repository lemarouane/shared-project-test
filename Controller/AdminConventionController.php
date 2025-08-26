<?php

namespace App\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Annotation\Route;
use Psr\Log\LoggerInterface;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Font;

class AdminConventionController extends AbstractController
{
    #[Route('/admin/convention-submissions', name: 'admin_convention_submissions')]
    public function index(ManagerRegistry $doctrine, LoggerInterface $logger): Response
    {
        try {
            $connEtudiant = $doctrine->getConnection('etudiant');
            $connApogee = $doctrine->getConnection('apogee');
            $logger->debug('Using etudiant connection for pgi_doc_db and apogee connection for ensat_apo');
        } catch (\Exception $e) {
            $logger->error('Failed to get database connections: ' . $e->getMessage());
            $this->addFlash('error', 'Erreur de connexion aux bases de données pgi_doc_db ou ensat_apo.');
            return $this->render('admin_convention/index.html.twig', [
                'submissions' => [],
            ]);
        }

        // Fetch all submissions with code from etudiants
        $query = "SELECT cs.id, cs.etudiant_id, cs.nom, cs.prenom, cs.convention_id, cs.zip_file, 
                         cs.date_submission, cs.etat, cs.mcal, cs.note2, cs.remarque, 
                         cs.annee_depart, cs.annee_soutenance, c.etablissement, c.periode, e.code
                  FROM convention_submission cs
                  LEFT JOIN conventiondd c ON cs.convention_id = c.id
                  LEFT JOIN etudiants e ON cs.etudiant_id = e.id
                  ORDER BY cs.date_submission DESC";

        try {
            $stmt = $connEtudiant->prepare($query);
            $submissions = $stmt->executeQuery()->fetchAllAssociative();

            // Fetch COD_IND from individu using etudiants.code as cod_etu
            $etudiantCodes = array_filter(array_column($submissions, 'code'), function ($code) {
                return !empty($code);
            });
            $codIndMap = [];
            if (!empty($etudiantCodes)) {
                $placeholders = implode(',', array_fill(0, count($etudiantCodes), '?'));
                $stmt = $connApogee->prepare("
                    SELECT cod_etu, COD_IND
                    FROM individu
                    WHERE cod_etu IN ($placeholders)
                ");
                $result = $stmt->executeQuery($etudiantCodes);
                $individuRecords = $result->fetchAllAssociative();
                $logger->debug('Fetched individu records: ' . json_encode($individuRecords));
                foreach ($individuRecords as $record) {
                    $codIndMap[$record['cod_etu']] = $record['COD_IND'];
                }
            } else {
                $logger->debug('No etudiant codes found for individu query');
            }

            // Fetch ins_adm_etp records using COD_IND
            $codInds = array_values($codIndMap);
            if (!empty($codInds)) {
                $placeholders = implode(',', array_fill(0, count($codInds), '?'));
                $stmt = $connApogee->prepare("
                    SELECT COD_IND, ETA_IAE, COD_ANU
                    FROM ins_adm_etp
                    WHERE COD_IND IN ($placeholders)
                ");
                $result = $stmt->executeQuery($codInds);
                $insAdmEtpRecords = $result->fetchAllAssociative();
                $logger->debug('Fetched ins_adm_etp records: ' . json_encode($insAdmEtpRecords));
                $insAdmEtpMap = [];
                foreach ($insAdmEtpRecords as $record) {
                    $insAdmEtpMap[$record['COD_IND']][] = $record;
                }
            } else {
                $insAdmEtpMap = [];
                $logger->debug('No COD_IND values found for ins_adm_etp query');
            }

            // Add status to each submission
            foreach ($submissions as &$submission) {
                $submission['status'] = 'Non Inscrit';
                $code = $submission['code'] ?? null;
                $anneeDepart = $submission['annee_depart'] ? (int)$submission['annee_depart'] : null;
                if ($code && isset($codIndMap[$code])) {
                    $codInd = $codIndMap[$code];
                    if ($anneeDepart && isset($insAdmEtpMap[$codInd])) {
                        foreach ($insAdmEtpMap[$codInd] as $record) {
                            $codAnu = (int)$record['COD_ANU'];
                            if ($record['ETA_IAE'] === 'E' && $codAnu == $anneeDepart) {
                                $submission['status'] = 'Inscrit';
                                break;
                            }
                        }
                    }
                }
            }

            $logger->debug("Fetched submissions: " . json_encode($submissions));
        } catch (\Exception $e) {
            $logger->error("Failed to fetch submissions: " . $e->getMessage());
            $this->addFlash('error', "Erreur lors de la récupération des soumissions : " . $e->getMessage());
            $submissions = [];
        }

        return $this->render('admin_convention/index.html.twig', [
            'submissions' => $submissions,
        ]);
    }

    #[Route('/admin/convention-submission/edit/{id}', name: 'admin_convention_edit', methods: ['POST'])]
    public function edit(Request $request, ManagerRegistry $doctrine, LoggerInterface $logger, int $id): Response
    {
        try {
            $connEtudiant = $doctrine->getConnection('etudiant');
            $logger->debug('Using etudiant connection for pgi_doc_db');
        } catch (\Exception $e) {
            $logger->error('Failed to get etudiant connection: ' . $e->getMessage());
            $this->addFlash('error', 'Erreur de connexion à la base de données pgi_doc_db.');
            return $this->redirectToRoute('admin_convention_submissions');
        }

        // Validate CSRF token
        if (!$this->isCsrfTokenValid('edit' . $id, $request->request->get('_token'))) {
            $logger->error('Invalid CSRF token for edit, submission ID: ' . $id);
            $this->addFlash('error', 'Jeton CSRF invalide.');
            return $this->redirectToRoute('admin_convention_submissions');
        }

        // Fetch submission to validate state
        $stmt = $connEtudiant->prepare("
            SELECT cs.id, cs.etat, cs.note2, cs.remarque
            FROM convention_submission cs
            WHERE cs.id = :id
        ");
        try {
            $submission = $stmt->executeQuery(['id' => $id])->fetchAssociative();
            if (!$submission) {
                $logger->error('Submission not found: ' . $id);
                $this->addFlash('error', 'Demande introuvable.');
                return $this->redirectToRoute('admin_convention_submissions');
            }
            if ($submission['etat'] !== 'En cours') {
                $logger->error('Cannot edit submission with etat: ' . $submission['etat'] . ', ID: ' . $id);
                $this->addFlash('error', 'Seules les demandes en cours peuvent être modifiées.');
                return $this->redirectToRoute('admin_convention_submissions');
            }
        } catch (\Exception $e) {
            $logger->error('Failed to fetch submission ID: ' . $id . ', error: ' . $e->getMessage());
            $this->addFlash('error', 'Erreur lors de la récupération de la soumission : ' . $e->getMessage());
            return $this->redirectToRoute('admin_convention_submissions');
        }

        // Process form data
        $note2 = $request->request->get('note2');
        $remarque = $request->request->get('remarque');

        // Validate note2
        if (!is_numeric($note2) || $note2 < 0 || $note2 > 20) {
            $logger->error('Invalid note2 value: ' . $note2 . ' for submission ID: ' . $id);
            $this->addFlash('error', 'La note doit être un nombre entre 0 et 20.');
            return $this->redirectToRoute('admin_convention_submissions');
        }

        try {
            $stmt = $connEtudiant->prepare("
                UPDATE convention_submission 
                SET note2 = :note2, remarque = :remarque
                WHERE id = :id AND etat = 'En cours'
            ");
            $stmt->executeQuery([
                'id' => $id,
                'note2' => $note2,
                'remarque' => $remarque,
            ]);
            $logger->debug('Submission updated: ID ' . $id . ', note2: ' . $note2 . ', remarque: ' . ($remarque ?? 'null'));
            $this->addFlash('success', 'La soumission a été mise à jour avec succès.');
        } catch (\Exception $e) {
            $logger->error('Failed to update submission ID: ' . $id . ', error: ' . $e->getMessage());
            $this->addFlash('error', 'Erreur lors de la mise à jour : ' . $e->getMessage());
        }

        return $this->redirectToRoute('admin_convention_submissions');
    }

    #[Route('/admin/convention-submission/validate/{id}', name: 'admin_convention_validate', methods: ['POST'])]
    public function validate(Request $request, ManagerRegistry $doctrine, LoggerInterface $logger, int $id): Response
    {
        try {
            $connEtudiant = $doctrine->getConnection('etudiant');
            $logger->debug('Using etudiant connection for pgi_doc_db');
        } catch (\Exception $e) {
            $logger->error('Failed to get etudiant connection: ' . $e->getMessage());
            $this->addFlash('error', 'Erreur de connexion à la base de données pgi_doc_db.');
            return $this->redirectToRoute('admin_convention_submissions');
        }

        if (!$this->isCsrfTokenValid('validate' . $id, $request->request->get('_token'))) {
            $logger->error('Invalid CSRF token for validate, submission ID: ' . $id);
            $this->addFlash('error', 'Jeton CSRF invalide.');
            return $this->redirectToRoute('admin_convention_submissions');
        }

        try {
            $stmt = $connEtudiant->prepare("
                UPDATE convention_submission 
                SET etat = 'Présélectionné'
                WHERE id = :id AND etat = 'En cours'
            ");
            $result = $stmt->executeQuery(['id' => $id]);
            if ($result->rowCount() === 0) {
                $logger->error('Submission not found or not in En cours state: ' . $id);
                $this->addFlash('error', 'Demande introuvable ou déjà traitée.');
            } else {
                $logger->debug('Submission validated: ID ' . $id);
                $this->addFlash('success', 'La soumission a été présélectionnée avec succès.');
            }
        } catch (\Exception $e) {
            $logger->error('Failed to validate submission ID: ' . $id . ', error: ' . $e->getMessage());
            $this->addFlash('error', 'Erreur lors de la présélection : ' . $e->getMessage());
        }

        return $this->redirectToRoute('admin_convention_submissions');
    }

    #[Route('/admin/convention-submission/refuse/{id}', name: 'admin_convention_refuse', methods: ['POST'])]
    public function refuse(Request $request, ManagerRegistry $doctrine, LoggerInterface $logger, int $id): Response
    {
        try {
            $connEtudiant = $doctrine->getConnection('etudiant');
            $logger->debug('Using etudiant connection for pgi_doc_db');
        } catch (\Exception $e) {
            $logger->error('Failed to get etudiant connection: ' . $e->getMessage());
            $this->addFlash('error', 'Erreur de connexion à la base de données pgi_doc_db.');
            return $this->redirectToRoute('admin_convention_submissions');
        }

        $motif = trim($request->request->get('motif'));
        $token = $request->request->get('_token');
        $logger->debug("Refuse request for submission ID: $id, motif: '$motif', token: '$token'");

        if (!$this->isCsrfTokenValid('refuse' . $id, $token)) {
            $logger->error("Invalid CSRF token for refuse, submission ID: $id, provided token: '$token'");
            $this->addFlash('error', 'Jeton CSRF invalide.');
            return $this->redirectToRoute('admin_convention_submissions');
        }

        if (empty($motif)) {
            $logger->error('No refusal motif provided for submission ID: ' . $id);
            $this->addFlash('error', 'Le motif de refus est requis.');
            return $this->redirectToRoute('admin_convention_submissions');
        }

        try {
            $stmt = $connEtudiant->prepare("
                UPDATE convention_submission 
                SET etat = :etat
                WHERE id = :id AND etat = 'En cours'
            ");
            $result = $stmt->executeQuery([
                'id' => $id,
                'etat' => 'Non Présélectionné: ' . $motif,
            ]);
            if ($result->rowCount() === 0) {
                $logger->error('Submission not found or not in En cours state: ' . $id);
                $this->addFlash('error', 'Demande introuvable ou déjà traitée.');
            } else {
                $logger->debug('Submission refused: ID ' . $id . ', motif: ' . $motif);
                $this->addFlash('success', 'La soumission a été marquée comme non présélectionnée avec succès.');
            }
        } catch (\Exception $e) {
            $logger->error('Failed to refuse submission ID: ' . $id . ', error: ' . $e->getMessage());
            $this->addFlash('error', 'Erreur lors du refus : ' . $e->getMessage());
        }

        return $this->redirectToRoute('admin_convention_submissions');
    }

    #[Route('/admin/convention-submission/admis/{id}', name: 'admin_convention_admis', methods: ['POST'])]
    public function admis(Request $request, ManagerRegistry $doctrine, LoggerInterface $logger, int $id): Response
    {
        try {
            $connEtudiant = $doctrine->getConnection('etudiant');
            $logger->debug('Using etudiant connection for pgi_doc_db');
        } catch (\Exception $e) {
            $logger->error('Failed to get etudiant connection: ' . $e->getMessage());
            $this->addFlash('error', 'Erreur de connexion à la base de données pgi_doc_db.');
            return $this->redirectToRoute('admin_convention_submissions');
        }

        if (!$this->isCsrfTokenValid('admis' . $id, $request->request->get('_token'))) {
            $logger->error('Invalid CSRF token for admis, submission ID: ' . $id);
            $this->addFlash('error', 'Jeton CSRF invalide.');
            return $this->redirectToRoute('admin_convention_submissions');
        }

        try {
            // Fetch the periode from the related conventiondd
            $stmt = $connEtudiant->prepare("
                SELECT c.periode
                FROM convention_submission cs
                LEFT JOIN conventiondd c ON cs.convention_id = c.id
                WHERE cs.id = :id
            ");
            $result = $stmt->executeQuery(['id' => $id]);
            $convention = $result->fetchAssociative();
            if (!$convention) {
                $logger->error('Submission or related convention not found: ' . $id);
                $this->addFlash('error', 'Demande ou convention associée introuvable.');
                return $this->redirectToRoute('admin_convention_submissions');
            }

            $periode = $convention['periode'] ?? null;
            if ($periode === null || !in_array($periode, [1, 2])) {
                $logger->error('Invalid or missing periode for submission ID: ' . $id);
                $this->addFlash('error', 'Période invalide ou non définie pour cette convention.');
                return $this->redirectToRoute('admin_convention_submissions');
            }

            $currentYear = (int) (new \DateTime())->format('Y');
            $anneeDepart = $currentYear + 1;
            // For ing/Ingénieur (periode=2), set annee_soutenance to 2027 (2025 + 2)
            // For ing/Master (periode=1), set annee_soutenance to 2026 (2025 + 1)
            $anneeSoutenance = $periode == 2 ? $currentYear + 2 : $currentYear + 1;

            $stmt = $connEtudiant->prepare("
                UPDATE convention_submission 
                SET etat = 'Admis', 
                    annee_depart = :annee_depart, 
                    annee_soutenance = :annee_soutenance
                WHERE id = :id AND etat = 'Présélectionné'
            ");
            $result = $stmt->executeQuery([
                'id' => $id,
                'annee_depart' => $anneeDepart,
                'annee_soutenance' => $anneeSoutenance,
            ]);
            if ($result->rowCount() === 0) {
                $logger->error('Submission not found or not in Présélectionné state: ' . $id);
                $this->addFlash('error', 'Demande introuvable ou pas présélectionnée.');
            } else {
                $logger->debug('Submission set to Admis: ID ' . $id . ', annee_depart: ' . $anneeDepart . ', annee_soutenance: ' . $anneeSoutenance);
                $this->addFlash('success', 'La soumission a été admise avec succès.');
            }
        } catch (\Exception $e) {
            $logger->error('Failed to set submission to Admis ID: ' . $id . ', error: ' . $e->getMessage());
            $this->addFlash('error', 'Erreur lors de l\'admission : ' . $e->getMessage());
        }

        return $this->redirectToRoute('admin_convention_submissions');
    }

    #[Route('/admin/convention-submissions/export-all', name: 'admin_convention_export_all', methods: ['GET'])]
    public function exportAll(ManagerRegistry $doctrine, LoggerInterface $logger): Response
    {
        try {
            $connEtudiant = $doctrine->getConnection('etudiant');
            $connApogee = $doctrine->getConnection('apogee');
            $logger->debug('Using etudiant connection for pgi_doc_db and apogee connection for ensat_apo');
        } catch (\Exception $e) {
            $logger->error('Failed to get database connections: ' . $e->getMessage());
            $this->addFlash('error', 'Erreur de connexion aux bases de données pgi_doc_db ou ensat_apo.');
            return $this->redirectToRoute('admin_convention_submissions');
        }

        // Fetch all submissions with code
        $query = "SELECT cs.id, cs.etudiant_id, cs.nom, cs.prenom, cs.convention_id, cs.zip_file, 
                         cs.date_submission, cs.etat, cs.mcal, cs.note2, cs.remarque, 
                         cs.annee_depart, cs.annee_soutenance, c.etablissement, c.periode, e.code
                  FROM convention_submission cs
                  LEFT JOIN conventiondd c ON cs.convention_id = c.id
                  LEFT JOIN etudiants e ON cs.etudiant_id = e.id
                  ORDER BY cs.date_submission DESC";
        try {
            $stmt = $connEtudiant->prepare($query);
            $submissions = $stmt->executeQuery()->fetchAllAssociative();

            // Fetch COD_IND from individu using etudiants.code as cod_etu
            $etudiantCodes = array_filter(array_column($submissions, 'code'), function ($code) {
                return !empty($code);
            });
            $codIndMap = [];
            if (!empty($etudiantCodes)) {
                $placeholders = implode(',', array_fill(0, count($etudiantCodes), '?'));
                $stmt = $connApogee->prepare("
                    SELECT cod_etu, COD_IND
                    FROM individu
                    WHERE cod_etu IN ($placeholders)
                ");
                $result = $stmt->executeQuery($etudiantCodes);
                $individuRecords = $result->fetchAllAssociative();
                $logger->debug('Fetched individu records: ' . json_encode($individuRecords));
                foreach ($individuRecords as $record) {
                    $codIndMap[$record['cod_etu']] = $record['COD_IND'];
                }
            } else {
                $logger->debug('No etudiant codes found for individu query');
            }

            // Fetch ins_adm_etp records using COD_IND
            $codInds = array_values($codIndMap);
            if (!empty($codInds)) {
                $placeholders = implode(',', array_fill(0, count($codInds), '?'));
                $stmt = $connApogee->prepare("
                    SELECT COD_IND, ETA_IAE, COD_ANU
                    FROM ins_adm_etp
                    WHERE COD_IND IN ($placeholders)
                ");
                $result = $stmt->executeQuery($codInds);
                $insAdmEtpRecords = $result->fetchAllAssociative();
                $logger->debug('Fetched ins_adm_etp records: ' . json_encode($insAdmEtpRecords));
                $insAdmEtpMap = [];
                foreach ($insAdmEtpRecords as $record) {
                    $insAdmEtpMap[$record['COD_IND']][] = $record;
                }
            } else {
                $insAdmEtpMap = [];
                $logger->debug('No COD_IND values found for ins_adm_etp query');
            }

            // Add status to each submission
            foreach ($submissions as &$submission) {
                $submission['status'] = 'Non Inscrit';
                $code = $submission['code'] ?? null;
                $anneeDepart = $submission['annee_depart'] ? (int)$submission['annee_depart'] : null;
                if ($code && isset($codIndMap[$code])) {
                    $codInd = $codIndMap[$code];
                    if ($anneeDepart && isset($insAdmEtpMap[$codInd])) {
                        foreach ($insAdmEtpMap[$codInd] as $record) {
                            $codAnu = (int)$record['COD_ANU'];
                            if ($record['ETA_IAE'] === 'E' && $codAnu == $anneeDepart) {
                                $submission['status'] = 'Inscrit';
                                break;
                            }
                        }
                    }
                }
            }

            $logger->debug("Fetched submissions for export: " . count($submissions));
        } catch (\Exception $e) {
            $logger->error("Failed to fetch submissions for export: " . $e->getMessage());
            $this->addFlash('error', "Erreur lors de la récupération des soumissions : " . $e->getMessage());
            return $this->redirectToRoute('admin_convention_submissions');
        }

        // Create spreadsheet
        $spreadsheet = new Spreadsheet();
        
        // Define styles
        $headerStyle = [
            'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF007BFF']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]],
        ];
        $dataStyle = [
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]],
        ];
        $titleStyle = [
            'font' => ['bold' => true, 'size' => 14, 'color' => ['argb' => 'FF000000']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFD3D3D3']],
        ];
        $hyperlinkStyle = [
            'font' => ['color' => ['argb' => 'FF0000FF'], 'underline' => Font::UNDERLINE_SINGLE],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]],
        ];

        $headers = [
            'ID', 'Code Étudiant', 'Nom', 'Prénom', 'Établissement', 'Fichier ZIP', 'Date de soumission',
            'État', 'MCAL', 'Note 2', 'Remarque', 'Année de départ', 'Année de soutenance', 'Statut'
        ];

        // Create sheets for each state
        $states = ['Admis', 'Présélectionné', 'Non Présélectionné', 'En cours'];
        foreach ($states as $index => $state) {
            $sheet = $index === 0 ? $spreadsheet->getActiveSheet() : $spreadsheet->createSheet();
            $sheet->setTitle($state);

            // Add title
            $sheet->setCellValue('A1', 'Soumissions - ' . $state);
            $sheet->mergeCells('A1:N1');
            $sheet->getStyle('A1:N1')->applyFromArray($titleStyle);
            $sheet->getRowDimension(1)->setRowHeight(40);

            // Headers
            $sheet->fromArray($headers, null, 'A2');
            $sheet->getStyle('A2:N2')->applyFromArray($headerStyle);
            $sheet->getRowDimension(2)->setRowHeight(30);

            // Filter submissions by state
            $filteredSubmissions = array_filter($submissions, function ($submission) use ($state) {
                return $submission['etat'] === $state || ($state === 'Non Présélectionné' && strpos($submission['etat'], 'Non Présélectionné') === 0);
            });

            // Add data
            $row = 3;
            foreach ($filteredSubmissions as $submission) {
                $zipUrl = $submission['zip_file'] ? 'http://localhost/e-doc/public/Uploads/conventions/' . $submission['zip_file'] : null;
                $data = [
                    $submission['id'],
                    $submission['code'] ?? '---',
                    $submission['nom'] ?? '---',
                    $submission['prenom'] ?? '---',
                    $submission['etablissement'] ?? '---',
                    $zipUrl ? '📥' : '---',
                    $submission['date_submission'] ? (new \DateTime($submission['date_submission']))->format('d/m/Y H:i') : '---',
                    $submission['etat'],
                    $submission['mcal'] ?? '---',
                    $submission['note2'] ?? '---',
                    $submission['remarque'] ?? '---',
                    $submission['annee_depart'] ?? '---',
                    $submission['annee_soutenance'] ?? '---',
                    $submission['status'],
                ];
                $sheet->fromArray($data, null, 'A' . $row);
                $sheet->getStyle('A' . $row . ':N' . $row)->applyFromArray($dataStyle);
                if ($zipUrl) {
                    $sheet->getCell('F' . $row)->getHyperlink()->setUrl($zipUrl);
                    $sheet->getCell('F' . $row)->getHyperlink()->setTooltip('Télécharger le fichier ZIP');
                    $sheet->getStyle('F' . $row)->applyFromArray($hyperlinkStyle);
                }
                $sheet->getRowDimension($row)->setRowHeight(25);
                $row++;
            }

            // Auto-size columns
            foreach (range('A', 'N') as $column) {
                $sheet->getColumnDimension($column)->setAutoSize(true);
            }
        }

        // Create response
        $writer = new Xlsx($spreadsheet);
        $filename = 'toutes_soumissions_' . date('Y_m_d') . '.xlsx';
        $response = new StreamedResponse(function () use ($writer) {
            $writer->save('php://output');
        });
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->headers->set('Content-Disposition', 'attachment;filename="' . $filename . '"');
        $response->headers->set('Cache-Control', 'max-age=0');

        return $response;
    }

    #[Route('/admin/convention-submission/export/{id}', name: 'admin_convention_export_student', methods: ['GET'])]
    public function exportStudent(ManagerRegistry $doctrine, LoggerInterface $logger, int $id): Response
    {
        try {
            $connEtudiant = $doctrine->getConnection('etudiant');
            $connApogee = $doctrine->getConnection('apogee');
            $logger->debug('Using etudiant connection for pgi_doc_db and apogee connection for ensat_apo');
        } catch (\Exception $e) {
            $logger->error('Failed to get database connections: ' . $e->getMessage());
            $this->addFlash('error', 'Erreur de connexion aux bases de données pgi_doc_db ou ensat_apo.');
            return $this->redirectToRoute('admin_convention_submissions');
        }

        // Fetch submission with code
        $query = "SELECT cs.id, cs.etudiant_id, cs.nom, cs.prenom, cs.convention_id, cs.zip_file, 
                         cs.date_submission, cs.etat, cs.mcal, cs.note2, cs.remarque, 
                         cs.annee_depart, cs.annee_soutenance, c.etablissement, c.periode, e.code
                  FROM convention_submission cs
                  LEFT JOIN conventiondd c ON cs.convention_id = c.id
                  LEFT JOIN etudiants e ON cs.etudiant_id = e.id
                  WHERE cs.id = :id";
        try {
            $stmt = $connEtudiant->prepare($query);
            $submission = $stmt->executeQuery(['id' => $id])->fetchAssociative();
            if (!$submission) {
                $logger->error('Submission not found for export: ' . $id);
                $this->addFlash('error', 'Demande introuvable.');
                return $this->redirectToRoute('admin_convention_submissions');
            }

            // Fetch status
            $submission['status'] = 'Non Inscrit';
            $code = $submission['code'] ?? null;
            $anneeDepart = $submission['annee_depart'] ? (int)$submission['annee_depart'] : null;
            if ($code && $anneeDepart) {
                $stmt = $connApogee->prepare("
                    SELECT cod_etu, COD_IND
                    FROM individu
                    WHERE cod_etu = :code
                ");
                $result = $stmt->executeQuery(['code' => $code]);
                $individuRecord = $result->fetchAssociative();
                if ($individuRecord) {
                    $codInd = $individuRecord['COD_IND'];
                    $stmt = $connApogee->prepare("
                        SELECT COD_IND, ETA_IAE, COD_ANU
                        FROM ins_adm_etp
                        WHERE COD_IND = :codInd
                    ");
                    $result = $stmt->executeQuery(['codInd' => $codInd]);
                    $insAdmEtpRecords = $result->fetchAllAssociative();
                    foreach ($insAdmEtpRecords as $record) {
                        $codAnu = (int)$record['COD_ANU'];
                        if ($record['ETA_IAE'] === 'E' && $codAnu == $anneeDepart) {
                            $submission['status'] = 'Inscrit';
                            break;
                        }
                    }
                }
            }
        } catch (\Exception $e) {
            $logger->error('Failed to fetch submission or status for export ID: ' . $id . ', error: ' . $e->getMessage());
            $this->addFlash('error', 'Erreur lors de la récupération de la soumission : ' . $e->getMessage());
            return $this->redirectToRoute('admin_convention_submissions');
        }

        // Create spreadsheet
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Étudiant_' . $submission['nom'] . '_' . $submission['prenom']);

        // Define styles
        $titleStyle = [
            'font' => ['bold' => true, 'size' => 14, 'color' => ['argb' => 'FF000000']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFD3D3D3']],
        ];
        $headerStyle = [
            'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF007BFF']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]],
        ];
        $dataStyle = [
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]],
        ];
        $hyperlinkStyle = [
            'font' => ['color' => ['argb' => 'FF0000FF'], 'underline' => Font::UNDERLINE_SINGLE],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]],
        ];

        // Add title
        $sheet->setCellValue('A1', 'Soumission - ' . $submission['nom'] . ' ' . $submission['prenom']);
        $sheet->mergeCells('A1:N1');
        $sheet->getStyle('A1:N1')->applyFromArray($titleStyle);
        $sheet->getRowDimension(1)->setRowHeight(40);

        // Headers
        $headers = [
            'ID', 'Code Étudiant', 'Nom', 'Prénom', 'Établissement', 'Fichier ZIP', 'Date de soumission',
            'État', 'MCAL', 'Note 2', 'Remarque', 'Année de départ', 'Année de soutenance', 'Statut'
        ];
        $sheet->fromArray($headers, null, 'A2');
        $sheet->getStyle('A2:N2')->applyFromArray($headerStyle);
        $sheet->getRowDimension(2)->setRowHeight(30);

        // Data
        $zipUrl = $submission['zip_file'] ? 'http://localhost/e-doc/public/Uploads/conventions/' . $submission['zip_file'] : null;
        $data = [
            $submission['id'],
            $submission['code'] ?? '---',
            $submission['nom'] ?? '---',
            $submission['prenom'] ?? '---',
            $submission['etablissement'] ?? '---',
            $zipUrl ? '📥' : '---',
            $submission['date_submission'] ? (new \DateTime($submission['date_submission']))->format('d/m/Y H:i') : '---',
            $submission['etat'],
            $submission['mcal'] ?? '---',
            $submission['note2'] ?? '---',
            $submission['remarque'] ?? '---',
            $submission['annee_depart'] ?? '---',
            $submission['annee_soutenance'] ?? '---',
            $submission['status'],
        ];
        $sheet->fromArray($data, null, 'A3');
        $sheet->getStyle('A3:N3')->applyFromArray($dataStyle);
        if ($zipUrl) {
            $sheet->getCell('F3')->getHyperlink()->setUrl($zipUrl);
            $sheet->getCell('F3')->getHyperlink()->setTooltip('Télécharger le fichier ZIP');
            $sheet->getStyle('F3')->applyFromArray($hyperlinkStyle);
        }
        $sheet->getRowDimension(3)->setRowHeight(25);

        // Auto-size columns
        foreach (range('A', 'N') as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }

        // Create response
        $writer = new Xlsx($spreadsheet);
        $filename = 'etudiant_' . $submission['nom'] . '_' . $submission['prenom'] . '_' . date('Y_m_d') . '.xlsx';
        $response = new StreamedResponse(function () use ($writer) {
            $writer->save('php://output');
        });
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->headers->set('Content-Disposition', 'attachment;filename="' . $filename . '"');
        $response->headers->set('Cache-Control', 'max-age=0');

        return $response;
    }

    #[Route('/admin/inscriptions-dd', name: 'admin_inscriptions_dd')]
    public function inscriptionsDD(ManagerRegistry $doctrine, LoggerInterface $logger): Response
    {
        try {
            $connEtudiant = $doctrine->getConnection('etudiant');
            $connApogee = $doctrine->getConnection('apogee');
            $logger->debug('Using etudiant connection for pgi_doc_db and apogee connection for ensat_apo');
        } catch (\Exception $e) {
            $logger->error('Failed to get database connections: ' . $e->getMessage());
            $this->addFlash('error', 'Erreur de connexion aux bases de données pgi_doc_db ou ensat_apo.');
            return $this->render('inscriptions_dd/index.html.twig', [
                'submissions' => [],
            ]);
        }

        // Fetch submissions with etat = 'Admis' from pgi_doc_db
        $query = "SELECT cs.id, cs.etudiant_id, cs.nom, cs.prenom, cs.convention_id, cs.zip_file, 
                         cs.date_submission, cs.etat, cs.mcal, cs.note2, cs.remarque, 
                         cs.annee_depart, cs.annee_soutenance, c.etablissement, c.periode, e.code
                  FROM convention_submission cs
                  LEFT JOIN conventiondd c ON cs.convention_id = c.id
                  LEFT JOIN etudiants e ON cs.etudiant_id = e.id
                  WHERE cs.etat = 'Admis'
                  ORDER BY cs.date_submission DESC";

        try {
            $stmt = $connEtudiant->prepare($query);
            $submissions = $stmt->executeQuery()->fetchAllAssociative();

            // Fetch COD_IND from individu using etudiants.code as cod_etu
            $etudiantCodes = array_filter(array_column($submissions, 'code'), function ($code) {
                return !empty($code);
            });
            $codIndMap = [];
            if (!empty($etudiantCodes)) {
                $placeholders = implode(',', array_fill(0, count($etudiantCodes), '?'));
                $stmt = $connApogee->prepare("
                    SELECT cod_etu, COD_IND
                    FROM individu
                    WHERE cod_etu IN ($placeholders)
                ");
                $result = $stmt->executeQuery($etudiantCodes);
                $individuRecords = $result->fetchAllAssociative();
                $logger->debug('Fetched individu records: ' . json_encode($individuRecords));
                foreach ($individuRecords as $record) {
                    $codIndMap[$record['cod_etu']] = $record['COD_IND'];
                }
            } else {
                $logger->debug('No etudiant codes found for individu query');
            }

            // Fetch ins_adm_etp records using COD_IND
            $codInds = array_values($codIndMap);
            if (!empty($codInds)) {
                $placeholders = implode(',', array_fill(0, count($codInds), '?'));
                $stmt = $connApogee->prepare("
                    SELECT COD_IND, ETA_IAE, COD_ANU
                    FROM ins_adm_etp
                    WHERE COD_IND IN ($placeholders)
                ");
                $result = $stmt->executeQuery($codInds);
                $insAdmEtpRecords = $result->fetchAllAssociative();
                $logger->debug('Fetched ins_adm_etp records: ' . json_encode($insAdmEtpRecords));
                $insAdmEtpMap = [];
                foreach ($insAdmEtpRecords as $record) {
                    $insAdmEtpMap[$record['COD_IND']][] = $record;
                }
            } else {
                $insAdmEtpMap = [];
                $logger->debug('No COD_IND values found for ins_adm_etp query');
            }

            // Add status to each submission
            foreach ($submissions as &$submission) {
                $submission['status'] = 'red';
                $code = $submission['code'] ?? null;
                $anneeDepart = $submission['annee_depart'] ? (int)$submission['annee_depart'] : null;
                if ($code && isset($codIndMap[$code])) {
                    $codInd = $codIndMap[$code];
                    if ($anneeDepart && isset($insAdmEtpMap[$codInd])) {
                        foreach ($insAdmEtpMap[$codInd] as $record) {
                            $codAnu = (int)$record['COD_ANU'];
                            if ($record['ETA_IAE'] === 'E' && $codAnu == $anneeDepart) {
                                $submission['status'] = 'green';
                                break;
                            }
                        }
                    }
                }
            }

            $logger->debug("Fetched Admis submissions: " . json_encode($submissions));
        } catch (\Exception $e) {
            $logger->error("Failed to fetch Admis submissions or status: " . $e->getMessage());
            $this->addFlash('error', "Erreur lors de la récupération des soumissions admises : " . $e->getMessage());
            $submissions = [];
        }

        return $this->render('inscriptions_dd/index.html.twig', [
            'submissions' => $submissions,
        ]);
    }

    #[Route('/admin/inscriptions-dd/export', name: 'admin_inscriptions_dd_export', methods: ['GET'])]
    public function exportInscriptionsDD(ManagerRegistry $doctrine, LoggerInterface $logger): Response
    {
        try {
            $connEtudiant = $doctrine->getConnection('etudiant');
            $connApogee = $doctrine->getConnection('apogee');
            $logger->debug('Using etudiant connection for pgi_doc_db and apogee connection for ensat_apo');
        } catch (\Exception $e) {
            $logger->error('Failed to get database connections: ' . $e->getMessage());
            $this->addFlash('error', 'Erreur de connexion aux bases de données pgi_doc_db ou ensat_apo.');
            return $this->redirectToRoute('admin_inscriptions_dd');
        }

        $query = "SELECT cs.id, cs.etudiant_id, cs.nom, cs.prenom, cs.convention_id, cs.zip_file, 
                         cs.date_submission, cs.etat, cs.mcal, cs.note2, cs.remarque, 
                         cs.annee_depart, cs.annee_soutenance, c.etablissement, c.periode, e.code
                  FROM convention_submission cs
                  LEFT JOIN conventiondd c ON cs.convention_id = c.id
                  LEFT JOIN etudiants e ON cs.etudiant_id = e.id
                  WHERE cs.etat = 'Admis'
                  ORDER BY cs.date_submission DESC";
        try {
            $stmt = $connEtudiant->prepare($query);
            $submissions = $stmt->executeQuery()->fetchAllAssociative();

            $etudiantCodes = array_filter(array_column($submissions, 'code'), function ($code) {
                return !empty($code);
            });
            $codIndMap = [];
            if (!empty($etudiantCodes)) {
                $placeholders = implode(',', array_fill(0, count($etudiantCodes), '?'));
                $stmt = $connApogee->prepare("
                    SELECT cod_etu, COD_IND
                    FROM individu
                    WHERE cod_etu IN ($placeholders)
                ");
                $result = $stmt->executeQuery($etudiantCodes);
                $individuRecords = $result->fetchAllAssociative();
                $logger->debug('Fetched individu records for export: ' . json_encode($individuRecords));
                foreach ($individuRecords as $record) {
                    $codIndMap[$record['cod_etu']] = $record['COD_IND'];
                }
            } else {
                $logger->debug('No etudiant codes found for individu export query');
            }

            $codInds = array_values($codIndMap);
            if (!empty($codInds)) {
                $placeholders = implode(',', array_fill(0, count($codInds), '?'));
                $stmt = $connApogee->prepare("
                    SELECT COD_IND, ETA_IAE, COD_ANU
                    FROM ins_adm_etp
                    WHERE COD_IND IN ($placeholders)
                ");
                $result = $stmt->executeQuery($codInds);
                $insAdmEtpRecords = $result->fetchAllAssociative();
                $logger->debug('Fetched ins_adm_etp records for export: ' . json_encode($insAdmEtpRecords));
                $insAdmEtpMap = [];
                foreach ($insAdmEtpRecords as $record) {
                    $insAdmEtpMap[$record['COD_IND']][] = $record;
                }
            } else {
                $insAdmEtpMap = [];
                $logger->debug('No COD_IND values found for ins_adm_etp export query');
            }

            foreach ($submissions as &$submission) {
                $submission['status'] = 'Non Inscrit';
                $code = $submission['code'] ?? null;
                $anneeDepart = $submission['annee_depart'] ? (int)$submission['annee_depart'] : null;
                if ($code && isset($codIndMap[$code])) {
                    $codInd = $codIndMap[$code];
                    if ($anneeDepart && isset($insAdmEtpMap[$codInd])) {
                        foreach ($insAdmEtpMap[$codInd] as $record) {
                            $codAnu = (int)$record['COD_ANU'];
                            if ($record['ETA_IAE'] === 'E' && $codAnu == $anneeDepart) {
                                $submission['status'] = 'Inscrit';
                                break;
                            }
                        }
                    }
                }
            }

            $logger->debug("Fetched Admis submissions for export: " . count($submissions));
        } catch (\Exception $e) {
            $logger->error("Failed to fetch Admis submissions for export: " . $e->getMessage());
            $this->addFlash('error', "Erreur lors de la récupération des soumissions admises : " . $e->getMessage());
            return $this->redirectToRoute('admin_inscriptions_dd');
        }

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Admis');

        $titleStyle = [
            'font' => ['bold' => true, 'size' => 14, 'color' => ['argb' => 'FF000000']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFD3D3D3']],
        ];
        $headerStyle = [
            'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF007BFF']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]],
        ];
        $dataStyle = [
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]],
        ];
        $hyperlinkStyle = [
            'font' => ['color' => ['argb' => 'FF0000FF'], 'underline' => Font::UNDERLINE_SINGLE],
            'alignment' => ['horizontal' => AlignmentHORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]],
        ];

        $sheet->setCellValue('A1', 'Soumissions - Admis');
        $sheet->mergeCells('A1:N1');
        $sheet->getStyle('A1:N1')->applyFromArray($titleStyle);
        $sheet->getRowDimension(1)->setRowHeight(40);

        $headers = [
            'ID', 'Code Étudiant', 'Nom', 'Prénom', 'Établissement', 'Fichier ZIP', 'Date de soumission',
            'État', 'MCAL', 'Note 2', 'Remarque', 'Année de départ', 'Année de soutenance', 'Statut'
        ];
        $sheet->fromArray($headers, null, 'A2');
        $sheet->getStyle('A2:N2')->applyFromArray($headerStyle);
        $sheet->getRowDimension(2)->setRowHeight(30);

        $row = 3;
        foreach ($submissions as $submission) {
            $zipUrl = $submission['zip_file'] ? 'http://localhost/e-doc/public/Uploads/conventions/' . $submission['zip_file'] : null;
            $data = [
                $submission['id'],
                $submission['code'] ?? '---',
                $submission['nom'] ?? '---',
                $submission['prenom'] ?? '---',
                $submission['etablissement'] ?? '---',
                $zipUrl ? '📥' : '---',
                $submission['date_submission'] ? (new \DateTime($submission['date_submission']))->format('d/m/Y H:i') : '---',
                $submission['etat'],
                $submission['mcal'] ?? '---',
                $submission['note2'] ?? '---',
                $submission['remarque'] ?? '---',
                $submission['annee_depart'] ?? '---',
                $submission['annee_soutenance'] ?? '---',
                $submission['status'],
            ];
            $sheet->fromArray($data, null, 'A' . $row);
            $sheet->getStyle('A' . $row . ':N' . $row)->applyFromArray($dataStyle);
            if ($zipUrl) {
                $sheet->getCell('F' . $row)->getHyperlink()->setUrl($zipUrl);
                $sheet->getCell('F' . $row)->getHyperlink()->setTooltip('Télécharger le fichier ZIP');
                $sheet->getStyle('F' . $row)->applyFromArray($hyperlinkStyle);
            }
            $sheet->getRowDimension($row)->setRowHeight(25);
            $row++;
        }

        foreach (range('A', 'N') as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }

        $writer = new Xlsx($spreadsheet);
        $filename = 'soumissions_admis_' . date('Y_m_d') . '.xlsx';
        $response = new StreamedResponse(function () use ($writer) {
            $writer->save('php://output');
        });
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->headers->set('Content-Disposition', 'attachment;filename="' . $filename . '"');
        $response->headers->set('Cache-Control', 'max-age=0');

        return $response;
    }
}