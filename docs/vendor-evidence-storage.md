# Vendor evidence storage

New KYC documents and registration payment proofs are stored on the
`vendor_private` disk under `storage/app/vendor-private`. Keep this directory
outside the web root, writable by the application, persistent across deployments,
and included in encrypted backups. Do not create a public symlink to it.

## Move existing evidence

The deployment runs the database migration that moves existing evidence after
the application changes are deployed. The authenticated download endpoints can
read legacy public files while migration is in progress. Existing public URLs
remain accessible until the files are moved or access is blocked at the web
server. Restrict access to `/storage/kyc/` and `/storage/registration-payments/`
at the web server or CDN during the migration where possible.

Back up both disks before deployment. To inspect the remaining files on the deployed server, run:

```sh
php artisan security:move-vendor-evidence
```

If the deployment migration did not complete, review the reported failures and retry:

```sh
php artisan security:move-vendor-evidence --apply
```

The command copies each file, verifies its SHA-256 hash, and removes the public
copy only after verification. It leaves conflicting files untouched and exits
with a failure status for files requiring review. Run the dry run again and
verify authorized downloads and denial of direct public URLs. Purge any CDN
cache containing the old URLs and investigate access logs for prior exposure.
