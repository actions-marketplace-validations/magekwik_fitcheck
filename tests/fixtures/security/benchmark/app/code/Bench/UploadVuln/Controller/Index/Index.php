<?php
namespace Bench\UploadVuln\Controller\Index;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Filesystem;
use Magento\MediaStorage\Model\File\UploaderFactory;

class Index implements HttpGetActionInterface
{
    public function __construct(
        private RequestInterface $request,
        private UploaderFactory $uploaderFactory,
        private Filesystem $filesystem,
    ) {
    }

    public function execute()
    {
        $uploader = $this->uploaderFactory->create(['fileId' => 'attachment']);
        $uploader->setAllowRenameFiles(true);
        $target = $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA)->getAbsolutePath('bench/uploads');
        $result = $uploader->save($target);

        return $result['file'] ?? '';
    }
}
