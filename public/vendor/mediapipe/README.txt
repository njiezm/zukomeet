MediaPipe Tasks Vision (Google), hébergé ici pour le flou d'arrière-plan de ZUKO Meet.

Aucun appel à un service extérieur : la bibliothèque, le moteur WebAssembly et le modèle sont servis par
meet.zuko.fr, et l'image de la caméra est traitée dans le navigateur. Rien ne quitte l'appareil.

Fichiers (non modifiés) :

- vision_bundle.mjs, wasm/vision_wasm_internal.js, wasm/vision_wasm_internal.wasm
  Paquet npm @mediapipe/tasks-vision 0.10.35 (https://www.npmjs.com/package/@mediapipe/tasks-vision),
  licence Apache 2.0 (fichier LICENSE). Seule la version WebAssembly « SIMD » est fournie : les navigateurs qui
  ne la connaissent pas n'ont pas le flou (le bouton est désactivé avec une explication).
  Les versions 1.x ne sont pas utilisées : elles envoient des statistiques d'usage à Google
  (odml.pa.googleapis.com).

- models/selfie_segmenter_landscape.tflite
  Modèle « Selfie segmentation » (paysage, float16), MediaPipe, licence Apache 2.0.
  Source : https://storage.googleapis.com/mediapipe-models/image_segmenter/selfie_segmenter_landscape/float16/latest/selfie_segmenter_landscape.tflite
  Fiche du modèle : https://developers.google.com/mediapipe/solutions/vision/image_segmenter#selfie-model

Empreintes SHA-256 :
55d7ab624fbb70dcc5adc4ae6d7ea9cfcb569139d3dbfbf2b1deafcb966bc0fe  vision_bundle.mjs
e7fd9858e8e8f221d9b96eddc11f8e077f263e0b7bbd79d3cbe882b134274f8c  wasm/vision_wasm_internal.js
6a5c64584c2ab61c763b6e204afbdbc7ce1caf7f5216187322bca8df94f646bc  wasm/vision_wasm_internal.wasm
490e9ea734313e0de10fa0cd9e3c6133e36ea4db2b7a49bde9ef019f72796b8e  models/selfie_segmenter_landscape.tflite
