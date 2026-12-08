<?php

namespace AcMarche\Travaux\Document;

use AcMarche\Travaux\Entity\Document;
use AcMarche\Travaux\Entity\Intervention;
use AcMarche\Travaux\Repository\DocumentRepository;
use AcMarche\Travaux\Service\FileHelper;
use DirectoryTree\ImapEngine\Attachment;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class DocumentHandler
{
    public function __construct(
        private readonly DocumentRepository $documentRepository,
        private readonly FileHelper $fileHelper,
        private readonly HeicConverter $heicConverter,
    ) {
    }

    /**
     * @param Intervention $intervention
     * @param UploadedFile $file
     * @return void
     */
    public function handleFromUpload(Intervention $intervention, UploadedFile $file): void
    {
        $fileName = md5(uniqid('', true)).'.'.$file->guessClientExtension();

        $mime = $file->getMimeType();
        $moved = $this->fileHelper->uploadFile(
            $intervention,
            $file,
            $fileName
        );
        [$fileName, $mime] = $this->convertHeic($moved->getPathname(), $fileName, $mime);
        $document = new Document();
        $document->setIntervention($intervention);
        $document->setFileName($fileName);
        $document->setMime($mime);
        $document->setUpdatedAt(new \DateTime('now'));
        $this->documentRepository->persist($document);
        $this->documentRepository->flush();
    }

    public function handleFromImap(Intervention $intervention, Attachment $attachment): void
    {
        $fileName = md5(uniqid('', true)).'.'.$attachment->extension();
        $directory = $this->fileHelper->path.DIRECTORY_SEPARATOR.$intervention->getId().DIRECTORY_SEPARATOR;

        $this->fileHelper->existOrCreateDirectory($directory);

        $attachment->save(
            $directory.$fileName
        );

        [$fileName, $mime] = $this->convertHeic($directory.$fileName, $fileName, $attachment->contentType());

        $document = new Document();
        $document->setIntervention($intervention);
        $document->setFileName($fileName);
        $document->setMime($mime);
        $document->setUpdatedAt(new \DateTime('now'));
        $this->documentRepository->persist($document);
        $this->documentRepository->flush();
    }

    /**
     * @return array{0: string, 1: string} file name and mime type, converted to JPEG for HEIC pictures
     */
    private function convertHeic(string $filePath, string $fileName, string $mime): array
    {
        if (!$this->heicConverter->supports($mime)) {
            return [$fileName, $mime];
        }

        $converted = $this->heicConverter->convert($filePath);

        return null === $converted ? [$fileName, $mime] : [$converted, 'image/jpeg'];
    }

    public function deleteOneDoc(Document $document): void
    {
        $this->fileHelper->deleteOneDoc($document);
    }
}