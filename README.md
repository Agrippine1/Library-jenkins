# Library Management System

A beginner-friendly full-stack library project for the Development Operations Docker assignment. Frontend: HTML/CSS/JavaScript served by Nginx. Backend: PHP 8.2 REST API on Apache. Database: MySQL 8.

## Requirements
- Docker Desktop installed and running on Windows
- PowerShell or Windows Terminal

## Run locally with Docker Compose
Open PowerShell in this project folder and run:

```powershell
docker compose up --build -d
docker compose ps
```

gOpen **http://localhost:8081** in your browser. The API health check is at **http://localhost:8081/api/health**.

To see logs:

```powershell
docker compose logs -f
```

To stop the application:

```powershell
docker compose down
```

To stop and delete the database volume (this permanently deletes saved library data):

```powershell
docker compose down -v
```

## Docker Hub: build, tag and push two images
Create these two public repositories on Docker Hub: `library-management-frontend` and `library-management-backend`. Replace `YOUR_DOCKERHUB_USERNAME` below with your Docker Hub username.

```powershell
docker login
docker build -t YOUR_DOCKERHUB_USERNAME/library-management-frontend:1.0 ./frontend
docker build -t YOUR_DOCKERHUB_USERNAME/library-management-backend:1.0 ./backend
docker push YOUR_DOCKERHUB_USERNAME/library-management-frontend:1.0
docker push YOUR_DOCKERHUB_USERNAME/library-management-backend:1.0
```

To test pulling the published images, remove the local images and pull them again:

```powershell
docker image rm YOUR_DOCKERHUB_USERNAME/library-management-frontend:1.0
docker image rm YOUR_DOCKERHUB_USERNAME/library-management-backend:1.0
docker pull YOUR_DOCKERHUB_USERNAME/library-management-frontend:1.0
docker pull YOUR_DOCKERHUB_USERNAME/library-management-backend:1.0
```

## Jenkins CI/CD and Kubernetes (Minikube)

The pipeline uses the existing `backend/Dockerfile` and `frontend/Dockerfile`, builds build-numbered images, pushes them to Docker Hub, and applies the manifests in `k8s/`. The backend and frontend both listen on port 80. The frontend's existing Nginx configuration reaches the backend through the Kubernetes Service named `backend`. No Ingress is used; access the website with `kubectl port-forward`.

### Prepare WSL and Minikube

Run these commands in Ubuntu/WSL as the account that will run the Jenkins agent:

```bash
docker info
kubectl config current-context
minikube status
sudo apt-get update
sudo apt-get install -y gettext-base
```

Docker Desktop WSL integration (or another working Docker daemon) must be enabled. Install `kubectl` if it is missing. Jenkins must be able to run `docker`, `kubectl`, and `envsubst`, and reach the Minikube API. If Jenkins runs as a separate Linux service account, verify these tools and cluster access as that account or configure a Jenkins agent under the WSL account.

Create a flattened kubeconfig for Jenkins while the `minikube` context is selected:

```bash
kubectl config use-context minikube
kubectl config view --raw --flatten --minify > "$HOME/minikube-jenkins-kubeconfig"
```

This file contains cluster credentials. Do not commit it; upload it to Jenkins as a **Secret file** credential. If Minikube changes its API address, recreate this credential from the current context.

### Configure Jenkins credentials

In **Manage Jenkins → Credentials**, add credentials in the System/Global store with these IDs:

| ID | Jenkins credential type | Value |
|---|---|---|
| `dockerhub` | Username with password | Docker Hub username and an access token |
| `mysql-root-password` | Secret text | A strong MySQL root password |
| `mysql-app-password` | Secret text | A strong password for the `library_user` application account |
| `minikube-kubeconfig` | Secret file | The flattened kubeconfig created above |

Use a Docker Hub access token rather than an account password. Jenkins injects the database passwords when it creates or updates the Kubernetes Secret; they are not stored in the repository. Keep both Docker Hub repositories public for the provided manifests, or configure an image-pull Secret if they are private.

For the public GitHub repository, Jenkins can check out without credentials. If you make it private, add a GitHub credential with repository read access and select it in the Jenkins job's SCM configuration.

### Create and run the Jenkins job

Create a **Pipeline** job, choose **Pipeline script from SCM**, select **Git**, and set:

- Repository URL: `https://github.com/Agrippine1/Library-jenkins.git`
- Branch: `*/main`
- Script path: `Jenkinsfile`

Save and choose **Build Now**. The stages validate the expected files, build both existing Docker contexts, run `tests/ci.sh` if you add one (otherwise tests are skipped), push build-numbered and `latest` tags, deploy, and wait for all three Deployments to become ready. Configure a GitHub webhook on this job if you want builds to start on each push.

The Jenkins agent needs Docker access and the `kubectl`/`envsubst` executables on its `PATH`. The `minikube-kubeconfig` credential must point to the same reachable cluster as the Minikube profile used for development.

### Kubernetes files

- `Jenkinsfile` checks out, validates, builds, tests when a test script exists, pushes images, deploys, and verifies rollouts.
- `k8s/namespace.yaml` creates the isolated `library-system` namespace.
- `k8s/configmap.yaml` stores non-secret connection settings and MySQL bootstrap SQL. Keep its SQL synchronized with `backend/database/init.sql`; MySQL runs it only when the persistent data directory is first initialized.
- `k8s/secret.yaml` is a template for the MySQL root and app passwords. Jenkins injects base64-encoded values at deploy time; do not apply it directly or commit actual passwords. Kubernetes Secret data is base64-encoded, not encrypted by base64.
- `k8s/mysql-pvc.yaml` requests persistent storage for MySQL.
- `k8s/mysql-deployment.yaml` runs MySQL 8 with probes, resource limits, the PVC, and bootstrap SQL.
- `k8s/mysql-service.yaml` gives the database the in-cluster DNS name `mysql`.
- `k8s/backend-deployment.yaml` runs PHP 8.2/Apache with DB settings and health probes.
- `k8s/backend-service.yaml` exposes the backend internally as `backend`, matching the existing Nginx proxy configuration.
- `k8s/frontend-deployment.yaml` runs the Nginx frontend with health probes.
- `k8s/frontend-service.yaml` exposes the website internally; use `kubectl port-forward` for local browser access.

Individual manifests are used instead of a combined deployment file so the pipeline can initialize and wait for MySQL before starting the application.

### Manual deployment and access

Build and push the images using the Docker Hub instructions above. Replace the sample username and tag with your own:

```bash
export BACKEND_IMAGE="docker.io/YOUR_DOCKERHUB_USERNAME/library-management-backend:1.0"
export FRONTEND_IMAGE="docker.io/YOUR_DOCKERHUB_USERNAME/library-management-frontend:1.0"
kubectl apply -f k8s/namespace.yaml
kubectl apply -f k8s/configmap.yaml -f k8s/mysql-pvc.yaml -f k8s/mysql-service.yaml -f k8s/mysql-deployment.yaml
```

For a manual deployment, create the database Secret interactively rather than putting passwords in shell history or a file:

```bash
read -rsp "MySQL root password: " MYSQL_ROOT_PASSWORD; echo
read -rsp "MySQL application password: " MYSQL_APP_PASSWORD; echo
export MYSQL_ROOT_PASSWORD MYSQL_APP_PASSWORD
MYSQL_ROOT_PASSWORD_B64="$(printf '%s' "$MYSQL_ROOT_PASSWORD" | base64 | tr -d '\n')"
MYSQL_APP_PASSWORD_B64="$(printf '%s' "$MYSQL_APP_PASSWORD" | base64 | tr -d '\n')"
export MYSQL_ROOT_PASSWORD_B64 MYSQL_APP_PASSWORD_B64
envsubst '${MYSQL_ROOT_PASSWORD_B64} ${MYSQL_APP_PASSWORD_B64}' < k8s/secret.yaml | kubectl apply -f -
kubectl rollout status deployment/mysql -n library-system --timeout=240s
envsubst '${BACKEND_IMAGE}' < k8s/backend-deployment.yaml | kubectl apply -f -
kubectl apply -f k8s/backend-service.yaml
envsubst '${FRONTEND_IMAGE}' < k8s/frontend-deployment.yaml | kubectl apply -f -
kubectl apply -f k8s/frontend-service.yaml
kubectl rollout status deployment/library-backend -n library-system --timeout=240s
kubectl rollout status deployment/library-frontend -n library-system --timeout=240s
unset MYSQL_ROOT_PASSWORD MYSQL_APP_PASSWORD
```

Open another WSL terminal and forward the frontend Service:

```bash
kubectl port-forward -n library-system service/frontend 8080:80
```

Open `http://localhost:8080`. To verify resources:

```bash
kubectl get deployments,pods,services,pvc -n library-system
kubectl describe pods -n library-system
kubectl logs -n library-system deployment/mysql
kubectl logs -n library-system deployment/library-backend
kubectl logs -n library-system deployment/library-frontend
```

### Troubleshooting

- **`kubectl` cannot connect:** check `minikube status`, `kubectl config current-context`, and the Jenkins kubeconfig file credential. Regenerate the flattened kubeconfig after Minikube's API address changes.
- **Docker permission/connection error:** verify `docker info` as the Jenkins agent account and check Docker Desktop's WSL integration or daemon availability.
- **`ImagePullBackOff`:** check the image names/tags in the Jenkins build log and that both Docker Hub repositories are public. Private repositories need an image-pull Secret.
- **PVC remains `Pending`:** check `kubectl get storageclass` and `kubectl describe pvc mysql-data -n library-system`; enable Minikube's storage provisioner.
- **MySQL or backend is not ready:** inspect `kubectl logs -n library-system deployment/mysql` and `kubectl describe pod -n library-system`. Bootstrap SQL runs only on an empty MySQL volume.
- **Frontend cannot reach API:** confirm the backend Service is named `backend` and both Services and Deployments are in `library-system`; inspect frontend and backend logs.
- **Resetting MySQL data:** deleting the PVC permanently deletes database data. Do this only when intended: `kubectl delete pvc mysql-data -n library-system`.

For a full test using the published images, edit `docker-compose.yml`: replace the `build: ./frontend` line with `image: YOUR_DOCKERHUB_USERNAME/library-management-frontend:1.0`, and replace `build: ./backend` with `image: YOUR_DOCKERHUB_USERNAME/library-management-backend:1.0`. Then run `docker compose up -d`.

## Project structure

```text
library_management_system/
├── backend/
│   ├── Dockerfile
│   ├── database/init.sql
│   ├── public/.htaccess
│   ├── public/index.php
│   └── src/db.php
├── frontend/
│   ├── Dockerfile
│   ├── nginx.conf
│   ├── index.html
│   ├── style.css
│   └── app.js
├── docker-compose.yml
├── Jenkinsfile
├── k8s/
│   ├── namespace.yaml
│   ├── configmap.yaml
│   ├── secret.yaml
│   ├── mysql-pvc.yaml
│   ├── mysql-deployment.yaml
│   ├── mysql-service.yaml
│   ├── backend-deployment.yaml
│   ├── backend-service.yaml
│   ├── frontend-deployment.yaml
│   └── frontend-service.yaml
├── .dockerignore
└── README.md
```

## Assignment evidence checklist
1. Screenshot of the project source folders and both Dockerfiles.
2. Screenshot of `docker compose ps` showing running containers.
3. Screenshot of the working website at `http://localhost:8081`.
4. Screenshot of `docker images` showing frontend and backend images.
5. Screenshot of both Docker Hub repositories and their pushed `1.0` tags.
6. Screenshot of successful `docker pull` commands and the app running from the published images.

## Notes
- The database is initialized only the first time the MySQL data volume is created. If you change `init.sql` and need a fresh database, use `docker compose down -v` (this deletes existing data) and start again.
- This is a classroom demonstration project, not a production-ready system. Add authentication, authorization, input validation, backups and secure secrets before real deployment.
