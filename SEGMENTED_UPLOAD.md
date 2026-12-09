# Resumable private uploads

For PDF creation or append, call mcp_upload_init (courseid, purpose, filename, filesize,
sha256 and optional preferred_chunk_size; cmid required for append). Send each binary
segment as canonical Base64 with its zero-based chunk_index, byte offset and binary
chunk_sha256 via mcp_upload_chunk. Every subsequent call includes courseid and upload_id.
Use mcp_upload_status to recover missing indices and mcp_upload_finalize to verify
the entire file and seal it. mcp_upload_list recovers an identifier if initialization
lost its response; mcp_upload_abort deletes unpublished temporary data.

The supported purposes are mod_superflipbook:create_activity and mod_superflipbook:add_pdf.
Chunk sizes: 64/128/256/512/1024 KiB. Default 256 KiB. File cap 40 MiB (also course/site
upload limits). Five active uploads per user and 100 site-wide; idle expiry two hours,
absolute transfer lifetime 24 hours. Publication receipts are retained for 30 days.
Each call authenticates and checks its destination capabilities. No public file URL
or client-controlled draft ID is accepted. The configured Moodle antivirus scans
the assembled file; PDF signature and SHA-256 are checked, not full PDF renderability.

Pass upload_id and file_sha256 to the updated Super Flipbook tool, alongside normal
activity parameters. Repeat identical parameters with the official confirmation_token
only after explicit user approval. If a response is lost after confirmation, use
mcp_upload_status to recover the publication receipt; do not blindly create another
activity. A publishing state means the outcome requires administrative reconciliation;
it is not automatically retried. Legacy Base64 calls remain supported.

The temporary file areas are private; only the final publication creates module content.
MCP clients must be able to slice and encode the original binary outside the language
model. No separate binary HTTP endpoint is supplied by this version.
