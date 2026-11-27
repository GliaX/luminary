IMAGE ?= ghcr.io/gliax/luminary:2.3.0-glia2

.PHONY: build push deploy

build:
	docker build -t $(IMAGE) image/

push: build
	docker push $(IMAGE)

deploy:
	kubectl apply -f deploy/luminary.yaml
	kubectl -n luminary rollout status deployment/luminary
