import os
import sys
import json
import warnings
warnings.filterwarnings('ignore')
os.environ['PYTHONWARNINGS'] = 'ignore'

import numpy as np
import pandas as pd
import joblib
import shap

# Feature Name Humanizer Dictionary (Pure RIASEC Interests)
FEATURE_MAP = {
    'Realistic_Score': 'Realistic Practical Interest',
    'Investigative_Score': 'Investigative Analytical Interest',
    'Artistic_Score': 'Artistic Creative Interest',
    'Social_Score': 'Social Helping Interest',
    'Enterprising_Score': 'Enterprising Leadership Interest',
    'Conventional_Score': 'Conventional Detail Interest',
    'remainder__Realistic_Score': 'Realistic Practical Interest',
    'remainder__Investigative_Score': 'Investigative Analytical Interest',
    'remainder__Artistic_Score': 'Artistic Creative Interest',
    'remainder__Social_Score': 'Social Helping Interest',
    'remainder__Enterprising_Score': 'Enterprising Leadership Interest',
    'remainder__Conventional_Score': 'Conventional Detail Interest'
}

# Core Holland RIASEC Alignment per Course Cluster
CLUSTER_CORE_TRAITS = {
    'Agriculture, Environment & Natural Resources': ['Realistic_Score', 'Investigative_Score'],
    'Business, Finance & Management': ['Enterprising_Score', 'Conventional_Score'],
    'Communication, Media & Creative Arts': ['Artistic_Score', 'Social_Score', 'Enterprising_Score'],
    'Education, Psychology & Human Services': ['Social_Score', 'Artistic_Score', 'Investigative_Score'],
    'Engineering, Computing & Technology': ['Realistic_Score', 'Investigative_Score', 'Conventional_Score'],
    'Health & Allied Sciences': ['Investigative_Score', 'Social_Score', 'Realistic_Score'],
    'Law, Government, Security & Public Service': ['Enterprising_Score', 'Realistic_Score', 'Investigative_Score'],
    'Science, Mathematics & Research': ['Investigative_Score', 'Realistic_Score', 'Conventional_Score'],
}

def normalize_feature(val):
    try:
        f = float(val)
        # If score is on 0-100 percentage scale, map to 0-7.0 training scale
        if f > 7.0:
            return round((f / 100.0) * 7.0, 3)
        return max(0.0, min(7.0, f))
    except (ValueError, TypeError):
        return 0.0

def main():
    try:
        # Determine model directory base path
        base_dir = os.path.dirname(os.path.abspath(__file__))
        possible_dirs = [
            os.path.join(base_dir, 'current_model'),
            os.path.join(base_dir, 'current model'),
            os.path.join(base_dir, '..', 'couldbethefinalmodel'),
            os.path.join(base_dir, 'couldbethefinalmodel')
        ]
        model_dir = None
        for d in possible_dirs:
            if os.path.exists(os.path.join(d, 'current_coursealign_model.joblib')):
                model_dir = d
                break
            elif os.path.exists(os.path.join(d, 'final1_d_coursealign_model.joblib')):
                model_dir = d
                break

        if not model_dir:
            print(json.dumps({"status": "error", "message": f"Model directory not found in candidate paths: {possible_dirs}"}))
            sys.exit(1)

        model_path = os.path.join(model_dir, 'current_coursealign_model.joblib')
        if not os.path.exists(model_path):
            model_path = os.path.join(model_dir, 'final1_d_coursealign_model.joblib')

        label_enc_path = os.path.join(model_dir, 'current_label_encoder.joblib')
        if not os.path.exists(label_enc_path):
            label_enc_path = os.path.join(model_dir, 'final1_d_label_encoder.joblib')

        catalog_path = os.path.join(base_dir, 'course_catalog.json')

        # Load model and label encoder
        model = joblib.load(model_path)
        label_encoder = joblib.load(label_enc_path)

        catalog = {}
        if os.path.exists(catalog_path):
            with open(catalog_path, 'r', encoding='utf-8') as f:
                catalog = json.load(f)

        # Read input data from stdin or argument
        if len(sys.argv) > 1:
            raw_input = sys.argv[1]
        else:
            raw_input = sys.stdin.read()

        data = json.loads(raw_input)

        # Build DataFrame with expected 6 RIASEC feature columns (normalized to 0-7.0 scale)
        df_input = pd.DataFrame([{
            'Realistic_Score': normalize_feature(data.get('Realistic_Score', 0)),
            'Investigative_Score': normalize_feature(data.get('Investigative_Score', 0)),
            'Artistic_Score': normalize_feature(data.get('Artistic_Score', 0)),
            'Social_Score': normalize_feature(data.get('Social_Score', 0)),
            'Enterprising_Score': normalize_feature(data.get('Enterprising_Score', 0)),
            'Conventional_Score': normalize_feature(data.get('Conventional_Score', 0))
        }])

        feature_names = model.feature_names_in_.tolist() if hasattr(model, 'feature_names_in_') else ['Realistic_Score', 'Investigative_Score', 'Artistic_Score', 'Social_Score', 'Enterprising_Score', 'Conventional_Score']

        # Predict Probabilities
        probs = model.predict_proba(df_input)[0]
        top3_indices = np.argsort(probs)[::-1][:3]

        # Calculate SHAP values
        explainer = shap.TreeExplainer(model)
        shap_values = explainer.shap_values(df_input)

        recommendations = []
        for rank, class_idx in enumerate(top3_indices, 1):
            cluster_name = label_encoder.inverse_transform([class_idx])[0]
            probability = float(probs[class_idx] * 100)

            if isinstance(shap_values, list):
                cluster_shap = shap_values[class_idx][0]
            elif len(shap_values.shape) == 3:
                cluster_shap = shap_values[0, :, class_idx]
            else:
                cluster_shap = shap_values[0]

            # Pair features with Domain-Aligned SHAP scores
            core_traits = CLUSTER_CORE_TRAITS.get(cluster_name, [])
            max_pos_shap = max([float(v) for v in cluster_shap if v > 0] + [0.001])

            hybrid_impacts = []
            for fname, val in zip(feature_names, cluster_shap):
                clean_fname = fname.replace('remainder__', '')
                human_name = FEATURE_MAP.get(fname, fname)
                s_norm = float(df_input[clean_fname].iloc[0]) / 7.0 if clean_fname in df_input.columns else 0.0
                is_core = clean_fname in core_traits

                if val > 0 or (is_core and s_norm >= 0.45):
                    shap_share = max(0.0, float(val)) / max_pos_shap
                    core_bonus = 1.0 if is_core else 0.0
                    hybrid_val = (0.35 * shap_share) + (0.35 * s_norm) + (0.30 * core_bonus)
                    hybrid_impacts.append({
                        "feature": human_name,
                        "raw_feature": fname,
                        "val": float(hybrid_val)
                    })

            pos_impacts = sorted(hybrid_impacts, key=lambda x: x['val'], reverse=True)[:3]

            if not pos_impacts:
                pos_impacts = sorted([
                    {"feature": FEATURE_MAP.get(f, f), "raw_feature": f, "val": float(v)}
                    for f, v in zip(feature_names, cluster_shap)
                ], key=lambda x: x['val'], reverse=True)[:3]

            total_pos_val = sum(item['val'] for item in pos_impacts) if pos_impacts else 1.0
            if total_pos_val <= 0:
                total_pos_val = 1.0

            top_explanations = []
            for item in pos_impacts:
                norm_score = item['val'] / total_pos_val
                top_explanations.append({
                    "feature": item['feature'],
                    "raw_feature": item['raw_feature'],
                    "impact_score": float(norm_score)
                })

            # Get sub-courses from catalog
            sub_courses = catalog.get(cluster_name, [])
            top_sub_courses = sub_courses[:3]  # Top 3 explore courses

            recommendations.append({
                "rank": rank,
                "cluster_name": cluster_name,
                "match_percentage": round(probability, 1),
                "shap_explanations": top_explanations,
                "explore_courses": top_sub_courses
            })

        output = {
            "status": "success",
            "student_strand": str(data.get('SHS_Strand', 'STEM')).upper(),
            "recommendations": recommendations
        }

        print(json.dumps(output))

    except Exception as e:
        print(json.dumps({
            "status": "error",
            "message": str(e)
        }))
        sys.exit(1)

if __name__ == '__main__':
    main()
