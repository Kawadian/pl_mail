**This fork publishes its image as `ghcr.io/kawadian/pl_mail`.** GHCR refuses a repository path
that is not lowercase, and the owner's name is `Kawadian`, so the first push to `main` built the
image and then failed to publish it. The workflow now lowercases the repository name before it
tags `latest` and the commit SHA.
