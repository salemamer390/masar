# ODIR HR

## Deploying

Before uploading files, run this check from the repository root with every file you plan to upload:

```bat
scripts\check-deploy-files.bat routes\web.php app\Http\Controllers\ExampleController.php
```

Upload only files listed under `Approved for upload`. If any file is refused or the check exits non-zero, stop, update your checkout from `main`, and run the check again. Never upload a file from a branch that is behind `main`. The check refreshes `origin/main` before comparing file bytes and requires Node.js.
