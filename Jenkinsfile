pipeline {
    agent any

    options {
        timestamps()
        disableConcurrentBuilds()
    }

    environment {
        DOCKERHUB_BACKEND_REPOSITORY = 'library-management-backend'
        DOCKERHUB_FRONTEND_REPOSITORY = 'library-management-frontend'
        K8S_NAMESPACE = 'library-system'
        // Name of the frontend Service in k8s/frontend-service.yaml
        FRONTEND_SERVICE_NAME = 'frontend'
    }

    stages {
        stage('Checkout') {
            steps {
                checkout scm
            }
        }

        stage('Validate project structure') {
            steps {
                sh '''
                    set -eu
                    test -f backend/Dockerfile
                    test -f backend/public/index.php
                    test -f backend/src/db.php
                    test -f backend/database/init.sql
                    test -f frontend/Dockerfile
                    test -f frontend/nginx.conf
                    test -f frontend/index.html
                    test -f k8s/namespace.yaml
                    test -f k8s/configmap.yaml
                    test -f k8s/mysql-deployment.yaml
                    test -f k8s/backend-deployment.yaml
                    test -f k8s/frontend-deployment.yaml
                    echo "Project structure is valid."
                '''
            }
        }

        stage('Prepare image tags') {
            steps {
                withCredentials([usernamePassword(
                    credentialsId: 'dockerhub',
                    usernameVariable: 'DOCKERHUB_USER',
                    passwordVariable: 'DOCKERHUB_TOKEN'
                )]) {
                    script {
                        env.BACKEND_IMAGE = "docker.io/${env.DOCKERHUB_USER}/${env.DOCKERHUB_BACKEND_REPOSITORY}:${env.BUILD_NUMBER}"
                        env.BACKEND_LATEST_IMAGE = "docker.io/${env.DOCKERHUB_USER}/${env.DOCKERHUB_BACKEND_REPOSITORY}:latest"
                        env.FRONTEND_IMAGE = "docker.io/${env.DOCKERHUB_USER}/${env.DOCKERHUB_FRONTEND_REPOSITORY}:${env.BUILD_NUMBER}"
                        env.FRONTEND_LATEST_IMAGE = "docker.io/${env.DOCKERHUB_USER}/${env.DOCKERHUB_FRONTEND_REPOSITORY}:latest"
                    }
                }

                echo "Images prepared for build ${BUILD_NUMBER}."
            }
        }

        stage('Build backend image') {
            steps {
                sh '''
                    set -eu
                    DOCKER_BUILDKIT=0 docker build --pull \
                        -t "$BACKEND_IMAGE" \
                        -t "$BACKEND_LATEST_IMAGE" \
                        ./backend
                '''
            }
        }

        stage('Build frontend image') {
            steps {
                sh '''
                    set -eu
                    DOCKER_BUILDKIT=0 docker build --pull \
                        -t "$FRONTEND_IMAGE" \
                        -t "$FRONTEND_LATEST_IMAGE" \
                        ./frontend
                '''
            }
        }

        stage('Run application tests') {
            steps {
                sh '''
                    set -eu

                    if [ -f tests/ci.sh ]; then
                        sh tests/ci.sh
                    else
                        echo "No tests/ci.sh test runner is present; skipping application tests."
                    fi
                '''
            }
        }

        stage('Push Docker images') {
            steps {
                withCredentials([usernamePassword(
                    credentialsId: 'dockerhub',
                    usernameVariable: 'DOCKERHUB_USER',
                    passwordVariable: 'DOCKERHUB_TOKEN'
                )]) {
                    sh '''
                        set -eu
                        umask 077

                        DOCKER_CONFIG="$(mktemp -d)"
                        export DOCKER_CONFIG

                        trap 'rm -rf "$DOCKER_CONFIG"' EXIT

                        printf '%s' "$DOCKERHUB_TOKEN" |
                            docker login \
                                --username "$DOCKERHUB_USER" \
                                --password-stdin

                        docker push "$BACKEND_IMAGE"
                        docker push "$BACKEND_LATEST_IMAGE"
                        docker push "$FRONTEND_IMAGE"
                        docker push "$FRONTEND_LATEST_IMAGE"
                    '''
                }
            }
        }

        stage('Deploy to Kubernetes') {
            steps {
                withCredentials([
                    file(
                        credentialsId: 'minikube-kubeconfig',
                        variable: 'KUBECONFIG'
                    ),
                    string(
                        credentialsId: 'mysql-root-password',
                        variable: 'MYSQL_ROOT_PASSWORD'
                    ),
                    string(
                        credentialsId: 'mysql-app-password',
                        variable: 'MYSQL_APP_PASSWORD'
                    )
                ]) {
                    sh '''
                        set -eu

                        kubectl config current-context
                        kubectl cluster-info

                        kubectl apply -f k8s/namespace.yaml
                        kubectl apply -f k8s/configmap.yaml

                        # Create the database Secret from Jenkins credentials.
                        umask 077
                        SECRET_ENV_FILE="$(mktemp)"
                        trap 'rm -f "$SECRET_ENV_FILE"' EXIT

                        printf 'MYSQL_ROOT_PASSWORD=%s\\nMYSQL_PASSWORD=%s\\n' \
                            "$MYSQL_ROOT_PASSWORD" \
                            "$MYSQL_APP_PASSWORD" > "$SECRET_ENV_FILE"

                        kubectl create secret generic library-db-credentials \
                            --namespace "$K8S_NAMESPACE" \
                            --from-env-file="$SECRET_ENV_FILE" \
                            --dry-run=client -o yaml | kubectl apply -f -

                        kubectl apply -f k8s/mysql-pvc.yaml
                        kubectl apply -f k8s/mysql-service.yaml
                        kubectl apply -f k8s/mysql-deployment.yaml

                        kubectl rollout status deployment/mysql \
                            --namespace "$K8S_NAMESPACE" \
                            --timeout=240s

                        envsubst '${BACKEND_IMAGE}' \
                            < k8s/backend-deployment.yaml |
                            kubectl apply -f -

                        kubectl apply -f k8s/backend-service.yaml

                        envsubst '${FRONTEND_IMAGE}' \
                            < k8s/frontend-deployment.yaml |
                            kubectl apply -f -

                        kubectl apply -f k8s/frontend-service.yaml
                    '''
                }
            }
        }

        stage('Verify Kubernetes deployment') {
            steps {
                withCredentials([
                    file(
                        credentialsId: 'minikube-kubeconfig',
                        variable: 'KUBECONFIG'
                    )
                ]) {
                    sh '''
                        set -eu

                        kubectl rollout status deployment/mysql \
                            --namespace "$K8S_NAMESPACE" \
                            --timeout=240s

                        kubectl rollout status deployment/library-backend \
                            --namespace "$K8S_NAMESPACE" \
                            --timeout=240s

                        kubectl rollout status deployment/library-frontend \
                            --namespace "$K8S_NAMESPACE" \
                            --timeout=240s

                        kubectl get deployments,pods,services,pvc \
                            --namespace "$K8S_NAMESPACE"
                    '''
                }
            }
        }

        stage('Publish application link') {
            steps {
                withCredentials([
                    file(
                        credentialsId: 'minikube-kubeconfig',
                        variable: 'KUBECONFIG'
                    )
                ]) {
                    script {
                        def values = sh(
                            script: '''
                                set -eu

                                node_ip=$(kubectl get nodes \
                                    -o jsonpath='{.items[0].status.addresses[?(@.type=="InternalIP")].address}')

                                node_port=$(kubectl get service "$FRONTEND_SERVICE_NAME" \
                                    --namespace "$K8S_NAMESPACE" \
                                    -o jsonpath='{.spec.ports[0].nodePort}')

                                printf '%s %s' "$node_ip" "$node_port"
                            ''',
                            returnStdout: true
                        ).trim().tokenize()

                        if (values.size() != 2) {
                            error("Could not read the node IP and NodePort. Make sure Service '${env.FRONTEND_SERVICE_NAME}' in k8s/frontend-service.yaml is type NodePort.")
                        }

                        env.FRONTEND_URL = "http://${values[0]}:${values[1]}"
                    }
                }
            }
        }
    }

    post {
        success {
            script {
                if (env.FRONTEND_URL?.trim()) {
                    echo "=============================================="
                    echo "Deployment SUCCESS - Build #${env.BUILD_NUMBER}"
                    echo "Open your application here: ${env.FRONTEND_URL}"
                    echo "=============================================="
                    currentBuild.description = "<a href=\"${env.FRONTEND_URL}\">${env.FRONTEND_URL}</a>"
                } else {
                    echo "Build succeeded, but no application link was generated."
                }
            }
        }
        failure {
            echo 'Build or deployment failed. No application link published; check the failed stage and pod logs.'
        }
    }
}