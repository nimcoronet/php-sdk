<?php

declare(strict_types=1);

namespace App\Controller;

use App\Support\ClientErrorFormatter;
use Coronet\Client;
use Coronet\ClientResponseError;
use Coronet\FileUpload;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final class NoteController extends AbstractController
{
    public function __construct(private readonly Client $pb)
    {
    }

    #[Route('/notes', name: 'app_notes', methods: ['GET'])]
    public function index(): Response
    {
        if (!$this->pb->authStore->isValid()) {
            $this->addFlash('error', 'Please sign in to view your notes.');

            return $this->redirectToRoute('app_signin');
        }

        $notes = [];
        try {
            // Own notes only: the collection rules restrict rows to `user = @request.auth.id`.
            foreach ($this->pb->collection('notes')->getFullList(['sort' => '-created']) as $record) {
                $image = $record->get('image');
                $imageName = is_string($image) && $image !== '' ? $image : null;
                $notes[] = [
                    'id' => $record->id,
                    'title' => (string) $record->get('title', ''),
                    'body' => (string) $record->get('body', ''),
                    'image' => $imageName,
                    'imageUrl' => $imageName !== null ? $this->pb->files->getURL($record, $imageName) : null,
                    'thumbUrl' => $imageName !== null ? $this->pb->files->getURL($record, $imageName, ['thumb' => '200x200']) : null,
                    'created' => (string) $record->get('created', ''),
                ];
            }
        } catch (ClientResponseError $error) {
            if ($error->status === 404) {
                $this->addFlash('error', 'The "notes" collection does not exist yet. Run "php bin/console app:setup" first.');
            } else {
                $this->addFlash('error', ClientErrorFormatter::format($error));
            }
        }

        $authRecord = $this->pb->authStore->record();
        $isGuest = (bool) ($authRecord?->get('anonymous', false));

        return $this->render('notes/index.html.twig', [
            'notes' => $notes,
            'isGuest' => $isGuest,
            'userLabel' => $isGuest ? 'Guest' : (string) ($authRecord?->get('email', '')),
        ]);
    }

    #[Route('/notes', name: 'app_notes_create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('note_create', (string) $request->request->get('_token', ''))) {
            $this->addFlash('error', 'Invalid or missing CSRF token. Please reload the page and try again.');

            return $this->redirectToRoute('app_notes');
        }

        $authRecord = $this->pb->authStore->record();
        if (!$this->pb->authStore->isValid() || $authRecord === null) {
            $this->addFlash('error', 'Please sign in to add notes.');

            return $this->redirectToRoute('app_signin');
        }

        $title = trim((string) $request->request->get('title', ''));
        $body = (string) $request->request->get('body', '');
        $payload = [
            'title' => $title,
            'body' => $body,
            'user' => $authRecord->id,
        ];

        $upload = $request->files->get('image');
        if ($upload instanceof UploadedFile) {
            if ($upload->isValid()) {
                $payload['image'] = new FileUpload(
                    $upload->getPathname(),
                    filename: $upload->getClientOriginalName(),
                    contentType: $upload->getClientMimeType() ?: 'application/octet-stream',
                );
            } elseif ($upload->getError() !== UPLOAD_ERR_NO_FILE) {
                $this->addFlash('error', 'Image upload failed: ' . $upload->getErrorMessage());

                return $this->redirectToRoute('app_notes');
            }
        }

        try {
            $this->pb->collection('notes')->create($payload);
            $this->addFlash('success', 'Note created.');
        } catch (ClientResponseError $error) {
            $this->addFlash('error', ClientErrorFormatter::format($error));
        }

        return $this->redirectToRoute('app_notes');
    }

    #[Route('/notes/{id}/delete', name: 'app_notes_delete', methods: ['POST'])]
    public function delete(string $id, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('note_delete', (string) $request->request->get('_token', ''))) {
            $this->addFlash('error', 'Invalid or missing CSRF token. Please reload the page and try again.');

            return $this->redirectToRoute('app_notes');
        }

        if (!$this->pb->authStore->isValid()) {
            $this->addFlash('error', 'Please sign in to manage notes.');

            return $this->redirectToRoute('app_signin');
        }

        try {
            $this->pb->collection('notes')->delete($id);
            $this->addFlash('success', 'Note deleted.');
        } catch (ClientResponseError $error) {
            $this->addFlash('error', ClientErrorFormatter::format($error));
        }

        return $this->redirectToRoute('app_notes');
    }
}
